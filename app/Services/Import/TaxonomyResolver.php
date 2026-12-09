<?php

namespace App\Services\Import;

use App\Models\Attribute;
use App\Models\AttributeValue;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Language;
use App\Models\Product;
use App\Models\Supplier;
use App\Support\Slug;
use App\Support\SpecTerms;
use App\Support\Text;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class TaxonomyResolver
{
    public const TRAIL = ' > ';

    protected const HIT_FLUSH_AT = 50;

    protected array $memo = [];

    protected array $pendingHits = [];

    protected const EMPTY_VALUES = ['-', '–', '—', 'N/A', 'n/a', 'null', 'None'];

    /* Some suppliers put a whole feature list ("Adjustable thermostat, Auto
       shut-off, ...") where one value belongs. That is no filter option anyone
       would tick, and past 255 characters it does not fit the label column and
       took the whole product down with it. The text still shows as the
       product's own spec line; it just does not become a filter value. */
    protected const MAX_FILTER_VALUE = 120;

    public function category(Supplier $supplier, ?string $name): ?Category
    {

        $name = trim((string) Text::utf8($name));

        if ($name === '') {
            return null;
        }

        $key = "cat:{$supplier->id}:{$name}";

        if (array_key_exists($key, $this->memo)) {

            if ($this->memo[$key] === null) {
                $this->countHit('supplier_category_map', $supplier, $name);
            }

            return $this->memo[$key];
        }

        $candidates = $this->trailCandidates($name);

        $rows = DB::table('supplier_category_map')
            ->where('supplier_id', $supplier->id)
            ->whereIn('external_name', $candidates)
            ->get()
            ->keyBy('external_name');

        foreach ($candidates as $candidate) {
            if (! $categoryId = $rows[$candidate]->category_id ?? null) {
                continue;
            }

            if ($candidate !== $name) {
                $this->park('supplier_category_map', $supplier, $name);
            }

            return $this->memo[$key] = Category::find($categoryId);
        }

        $this->park('supplier_category_map', $supplier, $name);

        return $this->memo[$key] = null;
    }

    protected function trailCandidates(string $name): array
    {
        $parts = array_map('trim', explode(self::TRAIL, $name));
        $candidates = [];

        for ($i = count($parts); $i > 0; $i--) {
            $candidates[] = implode(self::TRAIL, array_slice($parts, 0, $i));
        }

        /* Last of all, the section's own name. A list that used to send its
           sections flat and now sends them with their parent would otherwise
           lose every pairing somebody had already made. The full trail still
           wins when it is paired, and it is parked either way, so the finer
           name is there to be paired later. */
        $candidates[] = end($parts);

        return array_values(array_filter(array_unique($candidates), fn (string $c) => $c !== ''));
    }

    public static function trail(?string ...$names): ?string
    {
        $parts = array_values(array_filter(array_map(
            fn (?string $n) => trim((string) $n),
            $names,
        ), fn (string $n) => $n !== ''));

        return $parts ? implode(self::TRAIL, $parts) : null;
    }

    public function brand(?string $name): ?Brand
    {
        $name = trim((string) $name);

        if ($name === '') {
            return null;
        }

        $slug = $this->fit(Slug::make($name) ?: Str::slug($name), 255);

        return $this->memo["brand:{$slug}"] ??= Brand::firstOrCreate(
            ['slug' => $slug],
            ['name' => $name, 'is_active' => true],
        );
    }

    public function attributeValue(Attribute $attribute, array $rows): ?AttributeValue
    {
        $rows = $this->normalizeProductRows($attribute, $rows);

        $default = Language::defaultCode();

        $raw = trim((string) (collect($rows)->firstWhere('locale', $default)['value']
            ?? collect($rows)->first()['value']
            ?? ''));

        if ($raw === '' || in_array($raw, self::EMPTY_VALUES, true) || mb_strlen($raw) > self::MAX_FILTER_VALUE) {
            return null;
        }

        $code = self::valueCode($raw);

        if ($code === '') {
            return null;
        }

        $typed = $this->typedValue($attribute, $raw);
        $key = "av:{$attribute->id}:{$code}";

        if (isset($this->memo[$key])) {
            $value = $this->memo[$key];

            return $typed === null || $this->matchesTypedValue($attribute, $value, $typed) ? $value : null;
        }

        $value = AttributeValue::firstOrCreate(
            ['attribute_id' => $attribute->id, 'code' => $code],
            [
                'sort_order' => 0,
                'color_hex' => collect($rows)->pluck('color')->filter()->first(),
            ],
        );

        if ($value->wasRecentlyCreated) {
            /* The code above is made from the supplier's own words, so the
               same "Black" still finds this value; only the label is Georgian. */
            $value->saveTranslations(SpecTerms::lines(
                collect($rows)
                    ->filter(fn ($r) => filled($r['value'] ?? null) && ! in_array(trim($r['value']), self::EMPTY_VALUES, true))
                    ->mapWithKeys(fn ($r) => [$r['locale'] => ['label' => trim($r['value'])]])
                    ->all(),
                'label',
            ));
        }

        if ($typed !== null && ! $this->matchesTypedValue($attribute, $value, $typed)) {
            return null;
        }

        return $this->memo[$key] = $value;
    }

    protected function typedValue(Attribute $attribute, string $raw): ?string
    {
        return match ($attribute->code) {
            RoomArea::ATTRIBUTE_CODE => RoomArea::normalize($raw, $attribute->unit),
            ScreenSize::ATTRIBUTE_CODE => ScreenSize::normalize($raw),
            default => null,
        };
    }

    protected function matchesTypedValue(Attribute $attribute, AttributeValue $value, string $expected): bool
    {
        $default = Language::defaultCode();
        $found = false;

        // Slugging removes decimal points, so distinct quantities can share an index.
        // Query fresh labels even for memo hits so a later edit cannot reuse stale quantity.
        foreach ($value->translations()->get(['locale', 'label']) as $translation) {
            $label = trim((string) $translation->label);

            if ($label === '') {
                continue;
            }

            if ($this->typedValue($attribute, $label) !== $expected) {
                return false;
            }

            $found = $found || $translation->locale === $default;
        }

        return $found;
    }

    public function normalizeProductRows(Attribute $attribute, array $rows, ?Product $product = null): array
    {
        if ($attribute->code === ScreenSize::ATTRIBUTE_CODE
            && $product !== null && in_array((int) $product->category_id, ScreenSize::CATEGORY_IDS, true)) {
            return ScreenSize::normalizeRows($rows);
        }

        return $attribute->code === RoomArea::ATTRIBUTE_CODE
            ? RoomArea::normalizeRows($rows, $attribute->unit)
            : $rows;
    }

    public function normalizeValue(Attribute $attribute, string $value): ?string
    {
        return $attribute->code === RoomArea::ATTRIBUTE_CODE
            ? RoomArea::normalize($value, $attribute->unit)
            : $value;
    }

    public function productAttribute(Supplier $supplier, Product $product, string $name, array $rows, bool $filterable = false): ?Attribute
    {
        $name = trim((string) Text::utf8($name));
        $categoryId = $product->category_id !== null ? (int) $product->category_id : null;

        if (ScreenSize::matches($categoryId, $name, $rows)) {
            $key = 'attr:television-diagonal';

            if (isset($this->memo[$key])) {
                return $this->memo[$key];
            }

            if ($attribute = Attribute::where('code', ScreenSize::ATTRIBUTE_CODE)->first()) {
                return $this->memo[$key] = $attribute;
            }
        }

        if (RoomArea::matches($categoryId, $name, $rows)) {
            $key = 'attr:room-area';

            if (isset($this->memo[$key])) {
                return $this->memo[$key];
            }

            if ($attribute = Attribute::where('code', RoomArea::ATTRIBUTE_CODE)->first()) {
                // Context decides this pairing; the supplier's global volume mapping stays intact.
                return $this->memo[$key] = $attribute;
            }
        }

        return $this->attribute($supplier, $name, $filterable);
    }

    protected function attributeCode(string $name): string
    {
        $code = Slug::make($name) ?: Str::slug($name);

        return $code !== '' ? $this->fit($code) : 'spec-'.substr(md5($name), 0, 8);
    }

    /*
     | What an answer is filed under. Said out loud so anything that wants to
     | look an answer up without creating it reads it the same way.
     */
    public static function valueCode(string $raw): string
    {
        $raw = trim($raw);

        if ($raw === '' || in_array($raw, self::EMPTY_VALUES, true)) {
            return '';
        }

        return self::fitTo(Slug::make($raw) ?: Str::slug($raw));
    }

    public static function fitTo(string $slug, int $max = 64): string
    {
        if (mb_strlen($slug) <= $max) {
            return $slug;
        }

        return rtrim(mb_substr($slug, 0, $max - 9), '-').'-'.substr(md5($slug), 0, 8);
    }

    protected function fit(string $slug, int $max = 64): string
    {
        if (mb_strlen($slug) <= $max) {
            return $slug;
        }

        return rtrim(mb_substr($slug, 0, $max - 9), '-').'-'.substr(md5($slug), 0, 8);
    }

    protected function park(string $table, Supplier $supplier, string $name): void
    {
        $exists = DB::table($table)
            ->where('supplier_id', $supplier->id)
            ->where('external_name', $name)
            ->exists();

        $exists
            ? DB::table($table)->where('supplier_id', $supplier->id)->where('external_name', $name)
                ->update(['hits' => DB::raw('hits + 1'), 'updated_at' => now()])
            : DB::table($table)->insert([
                'supplier_id' => $supplier->id,
                'external_name' => $name,
                'hits' => 1,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
    }

    public function attribute(Supplier $supplier, string $name, bool $filterable = false): ?Attribute
    {

        $name = trim((string) Text::utf8($name));

        if ($name === '') {
            return null;
        }

        $key = "attr:{$supplier->id}:{$name}";

        if (isset($this->memo[$key])) {
            return $this->memo[$key];
        }

        $row = DB::table('supplier_attribute_map')
            ->where('supplier_id', $supplier->id)
            ->where('external_name', $name)
            ->first();

        if ($row?->attribute_id) {
            return $this->memo[$key] = Attribute::find($row->attribute_id);
        }

        $attribute = Attribute::firstOrCreate(
            ['code' => $this->attributeCode($name)],
            [
                'type' => Str::contains(Str::lower($name), ['color', 'ფერი']) ? 'color' : 'select',
                'is_filterable' => $filterable,
                'is_variant' => false,
                'sort_order' => 100,
            ],
        );

        if ($attribute->wasRecentlyCreated) {
            $attribute->saveTranslations(SpecTerms::lines([Language::defaultCode() => ['name' => $name]], 'name'));
        }

        DB::table('supplier_attribute_map')->updateOrInsert(
            ['supplier_id' => $supplier->id, 'external_name' => $name],
            ['attribute_id' => $attribute->id, 'updated_at' => now(), 'created_at' => now()],
        );

        return $this->memo[$key] = $attribute;
    }

    public function forget(): void
    {
        $this->memo = [];
    }

    protected function countHit(string $table, Supplier $supplier, string $name): void
    {
        $this->pendingHits[$table][$supplier->id][$name] =
            ($this->pendingHits[$table][$supplier->id][$name] ?? 0) + 1;

        $total = 0;

        foreach ($this->pendingHits as $suppliers) {
            foreach ($suppliers as $names) {
                $total += array_sum($names);
            }
        }

        if ($total >= self::HIT_FLUSH_AT) {
            $this->flushHits();
        }
    }

    public function flushHits(): void
    {
        foreach ($this->pendingHits as $table => $suppliers) {
            foreach ($suppliers as $supplierId => $names) {
                foreach ($names as $name => $hits) {
                    DB::table($table)
                        ->where('supplier_id', $supplierId)
                        ->where('external_name', $name)
                        ->update(['hits' => DB::raw('hits + '.(int) $hits), 'updated_at' => now()]);
                }
            }
        }

        $this->pendingHits = [];
    }
}
