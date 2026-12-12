<?php

namespace App\Services\Feeds;

use App\Models\Category;
use App\Models\Product;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use XMLReader;
use XMLWriter;

abstract class ProductFeed
{
    protected array $config;

    protected int $written = 0;

    protected array $skipped = ['price' => 0, 'no_name' => 0, 'no_image' => 0, 'no_category' => 0];

    public function __construct()
    {
        $this->config = config('feeds.'.$this->key());
    }

    abstract protected function key(): string;

    abstract protected function writeItem(XMLWriter $xml, Product $product): void;

    public function generate(): string
    {
        $previous = app()->getLocale();
        $path = Storage::disk('local')->path($this->config['path']);
        $directory = dirname($path);
        $temporary = null;
        $lastProductId = null;
        $stage = 'initialize';
        $this->written = 0;
        $this->skipped = array_fill_keys(array_keys($this->skipped), 0);

        try {
            app()->setLocale($this->config['locale']);

            if (! is_dir($directory) && ! mkdir($directory, 0755, true)) {
                throw new RuntimeException('Feed directory could not be created.');
            }

            $temporary = tempnam($directory, '.'.$this->key().'-');
            if ($temporary === false || dirname($temporary) !== realpath($directory)) {
                throw new RuntimeException('Feed temporary file could not be created.');
            }

            $xml = new XMLWriter;
            if (! $xml->openUri($temporary)) {
                throw new RuntimeException('Feed temporary file could not be opened.');
            }
            $xml->setIndent(true);
            $xml->setIndentString('  ');
            $xml->startDocument('1.0', 'UTF-8');
            $xml->startElement('rss');
            $xml->writeAttribute('version', '2.0');
            $xml->writeAttribute('xmlns:g', 'http://base.google.com/ns/1.0');
            $xml->startElement('channel');
            $xml->writeElement('title', $this->config['title']);
            $xml->writeElement('link', config('app.url'));
            $xml->writeElement('description', $this->config['description']);

            $stage = 'write_products';
            $processed = 0;
            $this->query()->chunkById(100, function ($products) use ($xml, &$lastProductId, &$processed): void {
                foreach ($products as $product) {
                    $lastProductId = $product->getKey();
                    $this->writeItem($xml, $product);
                    $processed++;
                }

                if ((int) ceil($processed / 100) % 10 === 0) {
                    error_log($this->key().' feed progress: '.$processed.' processed; '.$this->written.' written; last product '.$lastProductId);
                }
                gc_collect_cycles();
            });

            $stage = 'validate';
            if (! $xml->endElement() || ! $xml->endElement() || ! $xml->endDocument() || $xml->flush() === false) {
                throw new RuntimeException('Feed output could not be completed.');
            }
            unset($xml);

            $this->validateCandidate($temporary);

            $stage = 'publish';
            if (! chmod($temporary, 0644) || ! rename($temporary, $path)) {
                throw new RuntimeException('Feed candidate could not replace the previous complete file.');
            }
            $temporary = null;

            Log::info($this->key().' feed generated', ['items' => $this->written] + $this->skipped);

            return $path;
        } catch (\Throwable $error) {
            Log::error($this->key().' feed generation failed', [
                'stage' => $stage,
                'last_product_id' => $lastProductId,
                'items' => $this->written,
                'error_type' => get_class($error),
            ]);
            throw new RuntimeException($this->key().' feed generation failed at '.$stage.'; last product '.($lastProductId ?? 'none').'.', 0, $error);
        } finally {
            if (is_string($temporary) && is_file($temporary)) {
                unlink($temporary);
            }
            app()->setLocale($previous);
        }
    }

    /** Never replace the last complete catalog with a truncated or empty one. */
    protected function validateCandidate(string $path): void
    {
        if ($this->written === 0) {
            throw new RuntimeException('Feed candidate has no products.');
        }

        $reader = new XMLReader;
        $previous = libxml_use_internal_errors(true);
        libxml_clear_errors();
        $ids = [];
        $items = 0;
        $closed = false;

        try {
            if (! $reader->open($path, null, LIBXML_NONET)) {
                throw new RuntimeException('Feed candidate could not be read.');
            }

            while ($reader->read()) {
                if ($reader->nodeType === XMLReader::ELEMENT && $reader->depth === 2 && $reader->localName === 'item') {
                    $items++;
                } elseif ($reader->nodeType === XMLReader::ELEMENT && $reader->depth === 3
                    && $reader->localName === 'id' && $reader->namespaceURI === 'http://base.google.com/ns/1.0') {
                    $id = trim($reader->readString());
                    if ($id === '' || isset($ids[$id])) {
                        throw new RuntimeException('Feed candidate includes a missing or duplicate product ID.');
                    }
                    $ids[$id] = true;
                } elseif ($reader->nodeType === XMLReader::END_ELEMENT && $reader->depth === 0 && $reader->localName === 'rss') {
                    $closed = true;
                }
            }

            if (! $closed || libxml_get_errors() !== [] || $items !== $this->written || count($ids) !== $items) {
                throw new RuntimeException('Feed candidate is incomplete or has a mismatched product count.');
            }
        } finally {
            $reader->close();
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    protected function query()
    {
        $excluded = $this->excludedCategoryIds();

        return Product::query()
            ->where('status', Product::STATUS_ACTIVE)
            ->whereNotNull('category_id')
            ->when($excluded, fn ($q) => $q->whereNotIn('category_id', $excluded))
            ->when($this->config['exclude_brands'], fn ($q) => $q
                ->whereDoesntHave('brand', fn ($b) => $b->whereIn('slug', $this->config['exclude_brands'])))
            ->withTranslation()
            ->with([
                'images',
                'brand',
                'livePromotions',
                'category' => fn ($q) => $q->withTranslation()->with(['parent' => fn ($p) => $p->withTranslation()]),
                'offers.supplier',
            ]);
    }

    protected function excludedCategoryIds(): array
    {
        $ids = $this->config['exclude_categories'];

        $hidden = Category::where('in_feed', false)->pluck('id')->all();
        $ids = array_unique(array_merge($ids, $hidden));

        if (! $ids) {
            return [];
        }

        return Category::whereIn('id', $ids)->get()
            ->flatMap(fn (Category $c) => $c->descendantAndSelfIds())
            ->unique()->values()->all();
    }

    protected function prices(Product $product): array
    {
        $selling = $product->sellingPrice();
        $shelf = (float) $product->price;

        $was = $selling < $shelf
            ? $shelf
            : ($product->old_price && (float) $product->old_price > $selling ? (float) $product->old_price : null);

        return [$selling, $was];
    }

    protected function skip(Product $product, string $name, float $price, ?string $image): bool
    {
        if ($name === '') {
            $this->skipped['no_name']++;

            return true;
        }

        if ($price < $this->config['min_price']) {
            $this->skipped['price']++;

            return true;
        }

        if (! $image) {
            $this->skipped['no_image']++;

            return true;
        }

        return false;
    }

    protected function money(float $amount): string
    {
        return number_format(round($amount), 2, '.', '').' '.$this->config['currency'];
    }

    protected function description(Product $product, string $name): string
    {
        $text = trim(strip_tags((string) ($product->summary ?: $product->description)));

        return $this->clean($text !== '' ? $text : $name, 5000);
    }

    protected function image(Product $product): ?string
    {
        $first = $product->images->sortBy('sort_order')->first();

        if (! $url = $first?->url()) {
            return null;
        }

        return str_starts_with($url, 'http') ? $url : url($url);
    }

    protected function gallery(Product $product): array
    {
        return $product->images->sortBy('sort_order')->skip(1)->take(10)
            ->map->url()->filter()->values()->all();
    }

    protected function productType(Category $category): string
    {
        return collect($category->ancestorsAndSelf())
            ->map(fn (Category $c) => $c->name)
            ->filter()
            ->implode(' > ');
    }

    protected function priceBand(float $price): string
    {
        return match (true) {
            $price < 200 => '0-200',
            $price < 500 => '200-500',
            $price < 1000 => '500-1000',
            $price < 2500 => '1000-2500',
            default => '2500+',
        };
    }

    protected function clean(string $value, int $limit): string
    {
        $value = html_entity_decode(strip_tags($value), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $value = preg_replace('/\s+/u', ' ', strip_tags($value));

        return mb_substr(trim($value), 0, $limit);
    }
}
