<?php

namespace App\Services\Import\Drivers\Gldg;

use App\Models\Supplier;
use App\Services\Import\JsonAnswerReader;
use App\Services\Import\ProductPayload;
use App\Services\Import\TaxonomyResolver;
use App\Services\Import\VariantKey;
use App\Support\Figure;

/*
 | Turns one product from GLDG's B2B catalogue (b2b.gldg.ge) into a product.
 |
 | The B2B site only answers a signed-in dealer, so the answers are collected
 | in the browser by the GLDG extension and uploaded on the JSON import page.
 |
 | The shelf price is the supplier's recommended retail price (rrp). Where GLDG
 | leaves it empty or zero, the dealer price plus a fixed share stands in. As
 | with the other shop-price suppliers it travels as the offer's cost and the
 | supplier carries no markup, so the shop sells at exactly that figure.
 */
class GldgJson implements JsonAnswerReader
{
    public const NO_RRP_PERCENT = 25;

    /* The extension asks for Georgian, so labels arrive in Georgian; English
       stays recognised for answers collected before that or left untranslated. */
    protected const BRAND = ['brand', 'ბრენდი', 'მწარმოებელი'];

    protected const WEIGHT = ['weight', 'წონა'];

    public function __construct(protected Supplier $supplier) {}

    public function read(string $json): array
    {
        $product = json_decode(trim($json), true);

        if (! is_array($product)) {
            return $this->no(__('admin.json_not_json'));
        }

        if (! isset($product['id']) || ! array_key_exists('price', $product)) {
            return $this->no(__('admin.json_no_product'));
        }

        $errors = [];
        $code = trim((string) ($product['sku'] ?? ''));

        if ($code === '') {
            /* GLDG's own id still ties the offer to one product; it is said
               out loud because it is not a code anyone else would recognise. */
            $code = 'g'.$product['id'];
            $errors[] = __('admin.json_gldg_no_sku', ['id' => $product['id']]);
        }

        $name = trim((string) ($product['name'] ?? ''));
        [$price, $previous, $source] = $this->prices($product);

        if ($name === '') {
            $errors[] = __('admin.json_no_name');
        }

        if ($price <= 0) {
            $errors[] = __('admin.json_no_price');
        }

        [$stock, $stockError] = $this->stock($product['stock_level'] ?? null);

        if ($stockError) {
            $errors[] = $stockError;
        }

        $locale = $this->supplier->config['locale'] ?? 'ka';
        $specs = $this->specs($product, $locale);
        $brand = $this->attribute($product, self::BRAND);
        $images = $this->images($product);
        $warehouses = (array) ($product['warehouse_stocks'] ?? []);

        $seen = [
            'id' => (int) $product['id'],
            'code' => $code,
            'name' => $name,
            'price' => $price,
            'previous' => $previous ?? 0.0,
            'price_source' => $source,
            'brand' => $brand,
            'category' => trim((string) ($product['category']['name'] ?? '')) ?: null,
            'parent_category' => null,
            'images' => $images,
            'specs_count' => count($specs),
            'weight' => $this->weight($product),
            'warranty' => null,
            'branches' => count($warehouses),
            'branches_in_stock' => count(array_filter(
                $warehouses,
                fn ($row) => $this->stock($row['level'] ?? null)[0] > 0,
            )),
            'stock' => $stock,
            'url' => null,
        ];

        if ($name === '' || $price <= 0) {
            return ['payload' => null, 'errors' => $errors, 'seen' => $seen];
        }

        $payload = new ProductPayload(
            externalId: $code,
            sku: $this->supplier->code.'-'.$code,
            costPrice: $price,
            oldCostPrice: $previous,
            stock: $stock,
            brandName: $brand,
            categoryName: TaxonomyResolver::trail(null, $seen['category']),
            translations: [$locale => ['name' => $name]],
            specs: $specs,
            images: $images,
            weight: $seen['weight'],
            variantGroup: VariantKey::fromSpecs($this->supplier->code, $brand, $name, $specs),
        );

        return ['payload' => $payload, 'errors' => $errors, 'seen' => $seen];
    }

    /**
     * The shelf price, the struck-through one if GLDG marks a drop, and which
     * rule produced them. Worked out here from GLDG's own figures, never from
     * a price written into the file, so an edited file cannot set the price.
     *
     * @return array{0: float, 1: ?float, 2: string}
     */
    protected function prices(array $product): array
    {
        $rrp = Figure::amount($product['rrp'] ?? null, Figure::DOT);

        if ($rrp > 0) {
            $was = Figure::amount($product['rrp_old'] ?? null, Figure::DOT);

            return [round($rrp, 2), $was > $rrp ? round($was, 2) : null, 'rrp'];
        }

        $uplift = 1 + (float) ($this->supplier->config['no_rrp_percent'] ?? self::NO_RRP_PERCENT) / 100;
        $dealer = Figure::amount($product['price'] ?? null, Figure::DOT);
        $was = Figure::amount($product['price_old'] ?? null, Figure::DOT);

        return [
            round($dealer * $uplift, 2),
            $was > $dealer ? round($was * $uplift, 2) : null,
            'price',
        ];
    }

    /*
     | GLDG gives a band, not a count: "gt10" is more than ten. The low end of
     | the band is what is promised, so "gt10" counts as ten and "lt10" as
     | one. Anything unfamiliar counts as none and is reported, so a new band
     | is noticed instead of quietly selling what may not be there.
     *
     * @return array{0: int, 1: ?string}
     */
    protected function stock(mixed $level): array
    {
        $band = strtolower(trim((string) $level));

        if ($band === '' || in_array($band, ['0', 'none', 'no', 'out', 'out_of_stock', 'outofstock', 'false'], true)) {
            return [0, null];
        }

        if (ctype_digit($band)) {
            return [(int) $band, null];
        }

        if (preg_match('/^(?:gt|gte|ge|over|more_than_?)(\d+)$/', $band, $m)) {
            return [max(1, (int) $m[1]), null];
        }

        if (preg_match('/^(?:lt|lte|le|under|less_than_?)(\d+)$/', $band) || in_array($band, ['low', 'few', 'limited'], true)) {
            return [1, null];
        }

        if (in_array($band, ['in_stock', 'instock', 'available', 'yes', 'true'], true)) {
            return [(int) ($this->supplier->config['stock_when_available'] ?? 5), null];
        }

        return [0, __('admin.json_gldg_unknown_stock', ['level' => $band])];
    }

    /**
     * @return array<int, string>
     */
    protected function images(array $product): array
    {
        $urls = [];

        foreach ((array) ($product['images'] ?? []) as $image) {
            $sizes = (array) ($image['src'] ?? []);

            /* The keys are widths; the widest is the one worth keeping. */
            krsort($sizes, SORT_NUMERIC);
            $urls[] = (string) (reset($sizes) ?: '');
        }

        /* image_url repeats the first photo at a smaller size; it only
           counts when the gallery is empty. */
        if (! array_filter($urls)) {
            $urls[] = (string) ($product['image_url'] ?? '');
        }

        return array_values(array_unique(array_filter(
            array_map('trim', $urls),
            fn (string $url) => str_starts_with($url, 'https://'),
        )));
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    protected function specs(array $product, string $locale): array
    {
        $specs = [];
        $seen = [];

        foreach ((array) ($product['attributes'] ?? []) as $group) {
            foreach ((array) $group as $name => $value) {
                $name = trim((string) $name);
                $value = is_scalar($value) ? trim((string) $value) : '';
                $key = mb_strtolower($name);

                /* The brand is the product's own field, not a line in its table. */
                if ($name === '' || $value === '' || in_array($key, self::BRAND, true) || isset($seen[$key])) {
                    continue;
                }

                $seen[$key] = true;
                $specs[] = [
                    'name' => $name,
                    'value' => $value,
                    'locale' => $locale,
                    'key' => false,
                    'filterable' => true,
                    'color' => null,
                ];
            }
        }

        return $specs;
    }

    protected function attribute(array $product, array $names): ?string
    {
        foreach ((array) ($product['attributes'] ?? []) as $group) {
            foreach ((array) $group as $name => $value) {
                if (in_array(mb_strtolower(trim((string) $name)), $names, true) && is_scalar($value) && trim((string) $value) !== '') {
                    return trim((string) $value);
                }
            }
        }

        return null;
    }

    /* "4.3 kg", "850 g" or "4.3 კგ" in the specifications; a payload carries grams. */
    protected function weight(array $product): ?int
    {
        foreach ((array) ($product['attributes'] ?? []) as $group) {
            foreach ((array) $group as $name => $value) {
                $label = mb_strtolower((string) $name);

                if (! array_filter(self::WEIGHT, fn ($word) => str_contains($label, $word))
                    || ! preg_match('/([\d.,]+)\s*(kg|g|კგ|გრ?)(?!\p{L})/iu', (string) $value, $m)) {
                    continue;
                }

                $amount = (float) str_replace(',', '.', $m[1]);
                $grams = in_array(mb_strtolower($m[2]), ['kg', 'კგ'], true) ? $amount * 1000 : $amount;

                return $grams > 0 ? (int) round($grams) : null;
            }
        }

        return null;
    }

    protected function no(string $why): array
    {
        return ['payload' => null, 'errors' => [$why], 'seen' => []];
    }
}
