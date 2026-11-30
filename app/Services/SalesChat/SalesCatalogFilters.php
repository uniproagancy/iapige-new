<?php

namespace App\Services\SalesChat;

use App\Models\Attribute;
use App\Models\AttributeValue;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Product;
use App\Services\Feeds\PrimaryFeature;
use App\Services\Feeds\PrimaryFeatureFormatter;
use App\Services\Import\RoomArea;
use App\Support\Catalog;
use App\Support\CategoryMainCharacteristicRules;
use App\Support\FilterMeasure;
use App\Support\Measure;
use App\Support\Slug;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class SalesCatalogFilters
{
    private const FILTER_LIMIT = 14;

    private const VALUE_LIMIT = 8;

    /** @var array<string, array> */
    private array $sidebar = [];

    private array $profiles = [];

    private array $coverage = [];

    private array $exactQuantities = [];

    /** Browse the public filters using only values assigned to products the shopper can buy. */
    public function choices(Builder $products, Category $category, ?SalesCatalogQuery $question = null): array
    {
        $eligible = (clone $products)->withoutEagerLoads();
        $productsOnShelf = (clone $eligible)->select('products.id')->toBase();
        $choices = DB::table('attribute_value_product as assigned')
            ->join('attribute_values as av', 'av.id', '=', 'assigned.attribute_value_id')
            ->join('attributes as a', 'a.id', '=', 'av.attribute_id')
            ->where('a.is_filterable', true)->whereNotIn('a.code', Catalog::RESERVED_FILTERS)
            ->whereIn('assigned.product_id', $productsOnShelf)
            ->selectRaw('a.id as attribute_id, av.id as value_id, count(*) as used')
            ->groupBy('a.id', 'av.id')->orderByDesc('used')->orderBy('av.id')
            ->when($question === null, fn ($query) => $query->limit(self::FILTER_LIMIT * self::VALUE_LIMIT))->get();

        $groups = Attribute::query()->withTranslation()->whereIntegerInRaw('id', $choices->pluck('attribute_id')->unique()->all())
            ->with(['values' => fn ($values) => $values->withTranslation()->whereIntegerInRaw('attribute_values.id', $choices->pluck('value_id')->all())])
            ->orderBy('sort_order')->orderBy('id')->get()
            ->map(fn (Attribute $attribute): array => [
                'attribute' => $attribute->code,
                'name' => self::text($attribute->name) ?: $attribute->code,
                'values' => $attribute->values->map(fn (AttributeValue $value): array => [
                    'code' => $value->code, 'label' => self::text($value->label) ?: $value->code,
                ])->values()->all(),
            ])->all();

        $brands = Brand::query()->whereHas('products', fn (Builder $q) => $q->whereIn('products.id', $productsOnShelf))
            ->orderBy('name')->limit(self::VALUE_LIMIT)->get(['slug', 'name'])
            ->map(fn (Brand $brand): array => ['code' => $brand->slug, 'label' => self::text($brand->name)])->all();

        if ($brands !== []) {
            array_unshift($groups, ['attribute' => 'brand', 'name' => __('catalog.brand'), 'values' => $brands]);
        }
        $storefront = collect($this->sidebarGroups($category))->map(fn (array $group): array => [
            'attribute' => $group['key'],
            'name' => self::text($group['name']),
            'values' => collect($group['items'])->map(fn (array $item): array => [
                'code' => $item['code'], 'label' => self::text($item['label']),
            ])->values()->all(),
        ])->all();

        return collect([...$storefront, ...$groups])->unique('attribute')
            ->map(function (array $group) use ($question): array {
                $values = collect($group['values'])->map(fn (array $value): array => $value + [
                    'relevance' => $question?->relevance($value['label'].' '.$value['code']) ?? 0,
                ])->sortByDesc('relevance')->take(self::VALUE_LIMIT);
                $group['relevance'] = 2 * ($question?->relevance($group['name'].' '.$group['attribute']) ?? 0)
                    + ($values->first()['relevance'] ?? 0);
                $group['values'] = $values->map(fn (array $value): array => [
                    'code' => $value['code'], 'label' => $value['label'],
                ])->values()->all();

                return $group;
            })->sortByDesc('relevance')->take(self::FILTER_LIMIT)
            ->map(fn (array $group): array => ['attribute' => $group['attribute'], 'name' => $group['name'], 'values' => $group['values']])
            ->values()->all();
    }

    public function apply(Builder $products, array $filters, ?Category $category): void
    {
        $picked = [];
        foreach ($filters as $filter) {
            $attribute = is_array($filter) && is_string($filter['attribute'] ?? null) ? trim($filter['attribute']) : '';
            $value = is_array($filter) && is_string($filter['value'] ?? null) ? trim($filter['value']) : '';
            if ($attribute === '' || $value === '' || mb_strlen($attribute) > 100 || mb_strlen($value) > 120) {
                $products->whereRaw('1 = 0');

                return;
            }
            if ($category !== null) {
                // Resolve the human-readable selection to the storefront's
                // own keys/codes; dependent groups use these picked values.
                $selection = $this->sidebarSelection($category, $attribute, $value);
                if ($selection !== null && ! ($selection[1]['coverage_verified'] ?? false) && ! ($selection[1]['exact_quantity_verified'] ?? false)) {
                    [$group, $item] = $selection;
                    $picked[$group['key']][] = $item['code'];
                } elseif ($selection === null && preg_match('/^[a-z0-9][a-z0-9_\-]*$/iD', $attribute)) {
                    $picked[$attribute][] = $value;
                }
            }
        }

        // The customer's real page has OR semantics within one checked group,
        // and AND semantics between groups. Preserve exactly that behavior.
        $pageGroups = [];
        foreach ($filters as $filter) {
            if ($category === null || ($filter['verified_page'] ?? null) !== true) {
                continue;
            }
            $choice = $this->sidebarSelection($category, $filter['attribute'], $filter['value'])
                ?? $this->sidebarSelection($category, $filter['attribute'], $filter['value'], $picked);
            if ($choice === null || $choice[0]['key'] !== $filter['attribute'] || $choice[1]['code'] !== $filter['value']) {
                $products->whereRaw('1 = 0');
                return;
            }
            $pageGroups[$choice[0]['key']][] = $choice;
        }
        foreach ($pageGroups as $choices) {
            $products->where(function (Builder $alternatives) use ($choices): void {
                foreach ($choices as [$group, $item]) {
                    $alternatives->orWhere(fn (Builder $one) => $this->applySelection($one, $group, $item));
                }
            });
        }

        foreach ($filters as $filter) {
            $attribute = trim($filter['attribute']);
            $value = trim($filter['value']);
            if ($category !== null && ($filter['verified_page'] ?? null) === true) {
                continue;
            }
            if (in_array(self::key($attribute), ['brand', 'brendi', 'manufacturer', 'mtsarmoebeli'], true)) {
                $products->whereHas('brand', fn (Builder $brands) => $brands->where(fn (Builder $q) =>
                    $this->exact($q, ['brands.slug', 'brands.name'], $value)));

                continue;
            }

            $selection = $category === null ? null : $this->sidebarSelection($category, $attribute, $value);
            $typed = SalesFeatureEvidence::from($attribute, $value);
            if ($typed === null && $selection !== null) {
                [$group, $item] = $selection;
                $typed = SalesFeatureEvidence::from($group['name'], $item['label']);
            }
            if ($typed === null && ($selection === null || ! isset($selection[1]['product_ids']))) {
                $aliases = [$selection[0]['name'] ?? $attribute, ...($selection[0]['attribute_codes'] ?? [])];
                $labels = Attribute::query()->withTranslation()
                    ->where(fn (Builder $q) => $this->matchAttribute($q, $attribute))->limit(4)->get();
                foreach ($labels as $known) {
                    $aliases = [...$aliases, $known->code, ...$known->translations->pluck('name')->all()];
                }
                $typed = SalesFeatureEvidence::labelled($attribute, $selection[1]['label'] ?? $value, $aliases);
            }
            // An opaque storefront choice already identifies the exact products
            // customers see after clicking that option. Do not widen that pick.
            if ($selection !== null && (($selection[1]['coverage_verified'] ?? false) || ($selection[1]['exact_quantity_verified'] ?? false) || ($attribute === $selection[0]['key'] && $value === $selection[1]['code']))) {
                $typed = null;
            }
            $measured = $typed?->requiresMeasuredUnit() ?? false;
            $products->where(function (Builder $matches) use ($attribute, $value, $category, $picked, $typed, $measured) {
                $matches->where(function (Builder $product) use ($attribute, $value, $category, $picked, $measured) {
                    if ($category !== null && $this->applySidebarChoice($product, $category, $attribute, $value, $picked)) {
                        return;
                    }
                    $product->whereHas('attributeValues', fn (Builder $values) => $values
                        ->whereHas('attribute', fn (Builder $attributes) => $this->matchAttribute($attributes, $attribute))
                        ->where(function (Builder $answers) use ($value, $measured): void {
                            $answers->whereHas('translations', fn (Builder $labels) => $this->exact($labels, ['label'], $value));
                            if (! $measured) {
                                $answers->orWhere(fn (Builder $codes) => $this->exact($codes, ['attribute_values.code'], $value));
                            }
                        }))
                        ->orWhereHas('specs', fn (Builder $specs) => $specs
                            ->whereHas('attribute', fn (Builder $attributes) => $this->matchAttribute($attributes, $attribute))
                            ->whereHas('translations', fn (Builder $labels) => $this->exact($labels, ['value'], $value)));
                });
                if ($typed !== null) {
                    $matches->orWhere(fn (Builder $publicEvidence) => $typed->apply($publicEvidence));
                }
            });
        }
    }

    /** The store maps virtual choices such as room area and screen bands to specific real values. */
    private function applySidebarChoice(Builder $products, Category $category, string $attribute, string $value, array $picked = []): bool
    {
        // Most choices already resolve against the ordinary shelf. Replay
        // the narrowed/dynamic shelf only for a truly dependent selection.
        $selection = $this->sidebarSelection($category, $attribute, $value)
            ?? ($picked === [] ? null : $this->sidebarSelection($category, $attribute, $value, $picked));
        if ($selection === null) {
            return false;
        }
        [$group, $item] = $selection;
        $this->applySelection($products, $group, $item);
        return true;
    }

    private function applySelection(Builder $products, array $group, array $item): void
    {
        if ($group['key'] === 'brand') {
            $products->whereHas('brand', fn (Builder $brand) => $brand->whereIn('slug', $item['codes'] ?? [$item['code']]));
        } elseif (isset($item['product_ids'])) {
            $products->whereIntegerInRaw('products.id', $item['product_ids']);
        } elseif (isset($item['sources'])) {
            $products->where(fn (Builder $q) => $q->whereRaw('1 = 0')
                ->orWhereHas('attributeValues', function (Builder $values) use ($item): void {
                    $values->where(function (Builder $pairs) use ($item): void {
                        foreach ($item['sources'] as $source => $codes) {
                            $pairs->orWhere(fn (Builder $pair) => $pair->whereIn('attribute_values.code', $codes)
                                ->whereHas('attribute', fn (Builder $a) => $a->where('code', $source)));
                        }
                    });
                }));
        } else {
            $products->withAttributeValue($group['key'], $item['codes'] ?? [$item['code']]);
        }
    }

    private function sidebarSelection(Category $category, string $attribute, string $value, array $picked = []): ?array
    {
        $key = self::key($attribute);
        $exact = [];
        $equivalent = [];
        foreach ($this->sidebarGroups($category, $picked) as $group) {
            $profile = $this->groupProfile($category, $group);
            $aliases = [$group['key'], $group['name'], ...($group['attribute_codes'] ?? []), ...($group['metric_attribute_codes'] ?? [])];
            if ($this->isCoverageGroup($group)) {
                $aliases = [...$aliases, ...RoomArea::attributeCodes(), 'area', 'coverage', 'room area', 'room coverage', 'maximum area', 'maximum coverage', 'ფართობი', 'ფართი', 'გასათბობი ფართობი', 'მაქსიმალური ფართობი', 'გათბობის ფართობი'];
            }
            if ($profile !== null) {
                $aliases = [...$aliases, $profile['kind'], $profile['profile_key'], ...($profile['caption'] ?? []), ...($profile['attributes'] ?? [])];
            }
            $direct = in_array($key, [self::key($group['key']), self::key($group['name'])], true);
            if (! $direct && ! $this->aliasMatches($attribute, $aliases)) {
                continue;
            }
            if ($this->isCoverageGroup($group) && ($coverage = $this->areaScalar($value, true)) !== null) {
                $pair = [$group, $this->coverageSelection($category, $group, $profile, $coverage)];
                if ($direct) {
                    return $pair;
                }
                $equivalent[] = $pair;
                continue;
            }
            $matchedHere = false;
            foreach ($group['items'] as $item) {
                $pair = [$group, $item];
                if (mb_strtolower(trim($value)) === mb_strtolower(trim($item['code'])) || self::key($value) === self::key($item['label'])) {
                    if ($direct) {
                        return $pair;
                    }
                    $exact[] = $pair;
                    $matchedHere = true;
                } elseif ($this->equivalentValue($value, (string) $item['label'], $profile)) {
                    $equivalent[] = $pair;
                    $matchedHere = true;
                }
            }
            if (! $matchedHere && ($quantity = $this->exactQuantitySelection($category, $group, $profile, $value)) !== null) {
                $equivalent[] = [$group, $quantity];
            }
        }

        // Never guess among two different visible choices. In particular 13 is
        // not a substring match for 130, 13–16 or an unrelated model code.
        $candidates = $exact !== [] ? $exact : $equivalent;
        if ($candidates !== []) {
            return count($candidates) === 1 ? $candidates[0] : null;
        }
        // Category facts also expose actual assigned filter values which the
        // storefront suppresses when coverage is sparse. Let their exact
        // human labels use the same safe value resolver, without making them
        // eligible as browser URL choices.
        if (str_starts_with($attribute, 'main-') || str_starts_with($value, 'main-choice-') || str_starts_with($value, 'quality-')) {
            return null;
        }
        $ids = $category->descendantAndSelfIds();
        $raw = [];
        $attributes = Attribute::query()->withTranslation()->where('is_filterable', true)
            ->where(fn (Builder $q) => $this->matchAttribute($q, $attribute))
            ->with(['values' => fn ($q) => $q->withTranslation()->whereHas('products', fn (Builder $p) => $p->listable()->whereIntegerInRaw('category_id', $ids))])->get();
        foreach ($attributes as $field) {
            foreach ($field->values as $answer) {
                $label = (string) $answer->label;
                if (mb_strtolower(trim($value)) === mb_strtolower(trim($answer->code)) || self::key($value) === self::key($label) || $this->equivalentValue($value, $label, null)) {
                    $raw[] = [['key' => $field->code, 'name' => $field->name], ['code' => $answer->code, 'label' => $label]];
                }
            }
        }
        return count($raw) === 1 ? $raw[0] : null;
    }

    private function groupProfile(Category $category, array $group): ?array
    {
        if (! str_starts_with($group['key'], 'main-')) {
            return null;
        }
        $id = (int) $category->id;
        if (! array_key_exists($id, $this->profiles)) {
            $this->profiles[$id] = app(CategoryMainCharacteristicRules::class)->profile($id);
        }
        $profile = $this->profiles[$id];
        return $profile !== null && in_array($group['key'], ['main-'.$profile['profile_key'], 'main-'.$profile['profile_key'].'-decimal'], true) ? $profile : null;
    }

    /** Coverage is a maximum capability rather than an exact physical size. The
     * storefront marks this particular family of rounded bands explicitly. */
    private function isCoverageGroup(array $group): bool
    {
        foreach ($group['items'] as $item) {
            if (str_starts_with($item['code'], 'area-max-') && ($item['reading']['dimension'] ?? null) === 'area') {
                return true;
            }
        }
        return false;
    }

    /** A scalar room size, not a manufacturer model number or an unrelated unit. */
    private function areaScalar(string $value, bool $allowBare): ?float
    {
        $value = trim($value);
        $bare = preg_match('/^\d{1,9}(?:[.,]\d{1,3})?$/uD', $value) === 1;
        if ($bare && ! $allowBare) {
            return null;
        }
        // Common natural Georgian expressions for a square-metre room.
        $value = (string) preg_replace('/^(\d+(?:[.,]\d+)?)\s*[- ]?\s*კვადრატ(?:ზე|ს|ი|იანი|ის|ული|ულ მეტრზე|ულ მეტრს|ული მეტრი|ული მეტრის)$/uD', '$1 მ²', $value);
        $reading = app(PrimaryFeatureFormatter::class)->measure('area', $value, $bare ? 'm2' : null);
        return $reading !== null && ($reading['high'] ?? null) === null ? (float) $reading['low'] : null;
    }

    /** Group labels are rounded display intervals; recover their real units
     * and bounds from the catalog's canonical keys (not the translated label). */
    private function quantityBands(array $group): array
    {
        $bands = [];
        foreach ($group['items'] as $item) {
            if (! preg_match('/^(?:quality|quantity)-band-quantity-([a-z]+)-([a-z]+)-(\d+(?:p\d+)?)-to-(\d+(?:p\d+)?)$/D', $item['code'], $parts)) {
                continue;
            }
            [, $dimension, $unit, $low, $high] = $parts;
            if ($dimension === 'area' || ! isset(Measure::UNITS[$dimension][$unit])) {
                continue;
            }
            $factor = Measure::factor($dimension, $unit);
            $bands[] = ['item' => $item, 'dimension' => $dimension, 'unit' => $unit,
                'low' => (float) str_replace('p', '.', $low) * $factor, 'high' => (float) str_replace('p', '.', $high) * $factor];
        }
        return $bands;
    }

    private function requestedQuantity(array $bands, ?array $profile, string $value, bool $allowBare): ?array
    {
        if ($bands === [] || count(array_unique(array_column($bands, 'dimension'))) !== 1) {
            return null;
        }
        $dimension = $bands[0]['dimension'];
        $units = array_values(array_unique(array_column($bands, 'unit')));
        $value = trim($value);
        $bare = preg_match('/^\d{1,9}(?:[.,]\d{1,3})?$/uD', $value) === 1;
        if ($bare && (! $allowBare || count($units) !== 1)) {
            return null;
        }
        $value = (string) preg_replace(['/ლიტრ(?:იანი|ის|ზე|ს)$/u', '/კილოგრამ(?:იანი|ის|ზე|ს)$/u', '/დუიმიანი$/u', '/სანტიმეტრ(?:იანი|ის)$/u'], ['ლიტრი', 'კილოგრამი', 'დუიმი', 'სანტიმეტრი'], $value);
        if ($profile !== null) {
            $formatter = app(PrimaryFeatureFormatter::class);
            $reading = $formatter->measure($profile['kind'], $value, $bare ? $units[0] : null);
            if ($reading === null || isset($reading['text']) || ($reading['high'] ?? null) !== null) {
                return null;
            }
            $unit = mb_strtolower($reading['unit']);
            if (! isset(Measure::UNITS[$dimension][$unit])) {
                return null;
            }
            return ['dimension' => $dimension, 'unit' => $unit, 'low' => $reading['low'] * Measure::factor($dimension, $unit), 'measurement' => $reading];
        }
        if (! preg_match('/^\s*(\d{1,9}(?:[.,]\d{1,3})?)\s*(.*?)\s*$/uD', $value, $parts)) {
            return null;
        }
        $unit = $bare ? $units[0] : null;
        $normalized = fn (string $word) => preg_replace('/[\s.]+/u', '', mb_strtolower($word));
        if ($unit === null) {
            foreach (Measure::UNITS[$dimension] as $key => $definition) {
                if (in_array($normalized($parts[2]), array_map($normalized, [$key, ...$definition['words']]), true)) {
                    $unit = $key;
                    break;
                }
            }
        }
        if ($unit === null) {
            return null;
        }
        return ['dimension' => $dimension, 'unit' => $unit, 'low' => (float) str_replace(',', '.', $parts[1]) * Measure::factor($dimension, $unit)];
    }

    /** A customer may request one exact quantity inside a display band. Match
     * the underlying proved measurement, never the whole rounded interval;
     * selected URL bands remain their own independent constraints. */
    private function exactQuantitySelection(Category $category, array $group, ?array $profile, string $value): ?array
    {
        $bands = $this->quantityBands($group);
        $wanted = $this->requestedQuantity($bands, $profile, $value, true);
        if ($wanted === null) {
            return null;
        }
        $cache = $category->id.'|'.$group['key'].'|'.hash('sha256', serialize([$wanted, $group['items']]));
        if (isset($this->exactQuantities[$cache])) {
            return $this->exactQuantities[$cache];
        }
        $selected = ['code' => 'verified-quantity-'.substr($cache, -24), 'label' => $value, 'exact_quantity_verified' => true, 'quantity_request' => $wanted];
        $candidateIds = [];
        $candidateSources = [];
        $tolerance = ($profile['kind'] ?? null) === 'screen_cm' ? 10.0 : 0.00001;
        foreach ($bands as $band) {
            if ($band['low'] > $wanted['low'] + $tolerance || $band['high'] < $wanted['low'] - $tolerance) {
                continue;
            }
            $item = $band['item'];
            $candidateIds = [...$candidateIds, ...($item['product_ids'] ?? [])];
            foreach ($item['sources'] ?? [$group['key'] => ($item['codes'] ?? [])] as $source => $codes) {
                $candidateSources[$source] = array_values(array_unique([...($candidateSources[$source] ?? []), ...$codes]));
            }
        }
        if ($profile !== null) {
            $ids = [];
            if ($candidateIds !== []) {
                $formatter = app(PrimaryFeatureFormatter::class);
                $selector = app(PrimaryFeature::class);
                $products = Product::query()->whereIntegerInRaw('products.id', array_unique($candidateIds))
                    ->select(['products.id', 'products.category_id'])->with($selector->eagerRelations())->get();
                foreach ($products as $product) {
                    $selection = $selector->selection($product);
                    $reading = $selection['measurement'] ?? [];
                    if (($selection['profile_key'] ?? null) === $profile['profile_key'] && ($selection['kind'] ?? null) === $profile['kind']
                        && ($reading['high'] ?? null) === null && isset($reading['low'])
                        && $formatter->equivalent($profile['kind'], $wanted['measurement'], $reading)) {
                        $ids[] = (int) $product->id;
                    }
                }
            }
            $selected['product_ids'] = $ids;
        } else {
            $matches = [];
            $context = array_values(array_unique([...$category->descendantAndSelfIds(), ...array_map(fn (Category $ancestor) => (int) $ancestor->id, $category->ancestorsAndSelf())]));
            foreach ($candidateSources as $source => $codes) {
                if ($codes === []) {
                    continue;
                }
                $answers = AttributeValue::query()->whereIn('code', $codes)->whereHas('attribute', fn (Builder $a) => $a->where('code', $source))
                    ->with(['attribute.translations', 'translations'])->get();
                foreach ($answers as $answer) {
                    $labels = $answer->translations->filter(fn ($translation) => trim((string) $translation->label) !== '');
                    if ($labels->isEmpty() || $labels->contains(function ($translation) use ($answer, $context, $wanted): bool {
                        $inspection = FilterMeasure::inspect($answer->attribute, (string) $translation->label, $context);
                        $r = $inspection['reading'];
                        return $r === null || ($inspection['reject'] ?? false) || ($r['high'] ?? null) !== null || isset($r['parts'])
                            || $r['dimension'] !== $wanted['dimension'] || abs($r['low'] - $wanted['low']) > 0.00001;
                    })) {
                        continue;
                    }
                    $matches[$source][] = $answer->code;
                }
            }
            if ($matches !== []) {
                $selected['sources'] = $matches;
            } else {
                $selected['product_ids'] = [];
            }
        }
        return $this->exactQuantities[$cache] = $selected;
    }

    /** Use the real catalog's rounded maximum bands to bound candidates, then
     * verify the source maximum in the boundary band. A 55 m² model in the
     * 50–60 band must not be presented as proved to cover 60 m². A 60 m² model
     * and a 70 m² model can both cover a 60 m² room. Exact clicked bands are
     * still separate constraints, intersected by apply(). */
    private function coverageSelection(Category $category, array $group, ?array $profile, float $amount): array
    {
        $cacheKey = $category->id.'|'.$group['key'].'|'.$amount.'|'.hash('sha256', serialize($group['items']));
        if (isset($this->coverage[$cacheKey])) {
            return $this->coverage[$cacheKey];
        }
        $selected = ['code' => 'verified-area-'.str_replace('.', '-', (string) $amount), 'label' => $amount.' მ²', 'coverage_verified' => true, 'coverage_amount' => $amount];
        $main = ($profile['kind'] ?? null) === 'area' && str_starts_with($group['key'], 'main-');
        $matched = [];
        $boundary = [];
        foreach ($group['items'] as $item) {
            $reading = $item['reading'] ?? null;
            if (! str_starts_with($item['code'], 'area-max-') || ($reading['dimension'] ?? null) !== 'area'
                || ($reading['high'] ?? $reading['low'] ?? 0) < $amount) {
                continue;
            }
            $values = $main ? ($item['product_ids'] ?? []) : ($item['codes'] ?? []);
            if ($reading['low'] >= $amount) {
                $matched = [...$matched, ...$values];
            } else {
                $boundary = [...$boundary, ...$values];
            }
        }
        $boundary = array_values(array_unique($boundary));
        if ($boundary !== []) {
            if ($main) {
                $selector = app(PrimaryFeature::class);
                $products = Product::query()->whereIntegerInRaw('products.id', $boundary)
                    ->select(['products.id', 'products.category_id'])->with($selector->eagerRelations())->get();
                foreach ($products as $product) {
                    $selection = $selector->selection($product);
                    $reading = $selection['measurement'] ?? [];
                    if (($selection['profile_key'] ?? null) === $profile['profile_key'] && ($selection['kind'] ?? null) === 'area'
                        && ($reading['high'] ?? $reading['low'] ?? 0) >= $amount) {
                        $matched[] = (int) $product->id;
                    }
                }
            } else {
                $formatter = app(PrimaryFeatureFormatter::class);
                $answers = AttributeValue::query()->whereIn('code', $boundary)
                    ->whereHas('attribute', fn (Builder $q) => $q->whereIn('code', array_unique([$group['key'], ...RoomArea::attributeCodes()])))
                    ->with(['attribute', 'translations'])->get()->groupBy('code');
                foreach ($answers as $code => $rows) {
                    $verified = true;
                    foreach ($rows as $answer) {
                        $labels = $answer->translations->filter(fn ($translation) => trim((string) $translation->label) !== '');
                        if ($labels->isEmpty() || $labels->contains(function ($translation) use ($formatter, $answer, $amount): bool {
                            $reading = $formatter->measure('area', (string) $translation->label, $answer->attribute?->unit);
                            return $reading === null || ($reading['high'] ?? $reading['low'] ?? 0) < $amount;
                        })) {
                            $verified = false;
                            break;
                        }
                    }
                    if ($verified) {
                        $matched[] = $code;
                    }
                }
            }
        }
        $selected[$main ? 'product_ids' : 'codes'] = array_values(array_unique($matched));
        return $this->coverage[$cacheKey] = $selected;
    }

    private function aliasMatches(string $attribute, array $aliases): bool
    {
        $key = self::key($attribute);
        $slug = self::key(Slug::make($attribute));
        foreach ($aliases as $alias) {
            if (is_string($alias) && ($key === self::key($alias) || ($slug !== '' && $slug === self::key(Slug::make($alias))))) {
                return true;
            }
        }
        return false;
    }

    private function equivalentValue(string $requested, string $label, ?array $profile): bool
    {
        // Main filters already have a shared physical-value parser. Reuse it
        // for exact quantities expressed in other units, languages and aliases.
        if ($profile !== null) {
            $formatter = app(PrimaryFeatureFormatter::class);
            $wanted = $formatter->measure($profile['kind'], $requested);
            $actual = $formatter->measure($profile['kind'], $label);
            if ($wanted !== null && $actual !== null) {
                $physical = fn (array $reading) => array_intersect_key($reading, array_flip(['low', 'high', 'unit', 'text', 'qualifier', 'separator']));
                if ($physical($wanted) === $physical($actual)) {
                    return true;
                }
            }
        }
        // Generic visible discrete quantities: compare a complete number and
        // optional unit, never a partial code, model number or numeric band.
        $number = '/^\s*(\d{1,9}(?:[.,]\d{1,3})?)\s*[- ]?\s*([\pL\s\p{So}\p{No}°]*?)\s*$/uD';
        if (! preg_match($number, $requested, $ask)) {
            return false;
        }
        if (! preg_match($number, $label, $choice)) {
            // Some exact main choices carry a role prefix (e.g. SSD 512 GB).
            // A bare requested number can identify the only numeric literal,
            // never one half of a range, resolution, or combined load.
            if (trim($ask[2]) !== '' || ! preg_match('/^\s*[\pL\s]+\s+(\d{1,9}(?:[.,]\d{1,3})?)\s*[\pL\s]*$/uD', $label, $prefixed)) {
                return false;
            }
            return (float) str_replace(',', '.', $ask[1]) === (float) str_replace(',', '.', $prefixed[1]);
        }
        if ((float) str_replace(',', '.', $ask[1]) !== (float) str_replace(',', '.', $choice[1])) {
            return false;
        }
        $unit = trim($ask[2]);
        return $unit === '' || ($choice[2] !== '' && $this->equivalentWords($unit, $choice[2]));
    }

    private function equivalentWords(string $first, string $second): bool
    {
        $first = self::key(Slug::make($first));
        $second = self::key(Slug::make($second));
        return $first !== '' && $second !== '' && ($first === $second
            || (strlen($first) >= 5 && strlen($second) >= 5 && substr($first, 0, 5) === substr($second, 0, 5)));
    }

    /** Exact visible URL choices, checked against the same shelf that generated them. */
    public function verifiedPageFilters(Category $category, array $filters): array
    {
        $picked = [];
        foreach (array_slice($filters, 0, 12) as $filter) {
            if (is_array($filter) && is_string($filter['attribute'] ?? null) && is_string($filter['value'] ?? null)) {
                if (mb_strlen($filter['attribute']) <= 100 && mb_strlen($filter['value']) <= 120) {
                    $picked[$filter['attribute']][] = $filter['value'];
                }
            }
        }
        $verified = [];
        foreach ($this->sidebarGroups($category, $picked) as $group) {
            foreach ($group['items'] as $item) {
                if (in_array($item['code'], $picked[$group['key']] ?? [], true)) {
                    $verified[] = ['attribute' => $group['key'], 'value' => $item['code'], 'name' => $group['name'], 'label' => $item['label'], 'verified_page' => true];
                }
            }
        }
        return $verified;
    }

    /** A resolved facet already tests these words against product evidence. */
    public function withoutDuplicateTerms(Category $category, array $terms, array $filters): array
    {
        foreach ($filters as $filter) {
            if (! is_array($filter) || ! is_string($filter['attribute'] ?? null) || ! is_string($filter['value'] ?? null)) {
                continue;
            }
            $selection = $this->sidebarSelection($category, $filter['attribute'], $filter['value']);
            if ($selection === null) {
                continue;
            }
            if ($selection[1]['coverage_verified'] ?? false) {
                // Natural equivalents such as '60 კვადრატული მეტრი' already
                // constrain the real product IDs. They are not model tokens.
                $amount = $selection[1]['coverage_amount'];
                for ($offset = 0; $offset < count($terms); $offset++) {
                    for ($length = min(3, count($terms) - $offset); $length >= 1; $length--) {
                        $phrase = implode(' ', array_slice($terms, $offset, $length));
                        $reading = $this->areaScalar($phrase, count($terms) === 1);
                        if ($reading !== null && abs($reading - $amount) < 0.00001) {
                            array_splice($terms, $offset, $length);
                            break 2;
                        }
                    }
                }
                continue;
            }
            if ($selection[1]['exact_quantity_verified'] ?? false) {
                $wanted = $selection[1]['quantity_request'];
                $bands = $this->quantityBands($selection[0]);
                $profile = $this->groupProfile($category, $selection[0]);
                for ($offset = 0; $offset < count($terms); $offset++) {
                    for ($length = min(3, count($terms) - $offset); $length >= 1; $length--) {
                        $phrase = implode(' ', array_slice($terms, $offset, $length));
                        $reading = $this->requestedQuantity($bands, $profile, $phrase, count($terms) === 1);
                        if ($reading !== null && $reading['dimension'] === $wanted['dimension'] && abs($reading['low'] - $wanted['low']) < 0.00001) {
                            array_splice($terms, $offset, $length);
                            break 2;
                        }
                    }
                }
                continue;
            }
            $label = $selection[1]['label'];
            $words = preg_split('/[^\pL\pN]+/u', mb_strtolower($label), -1, PREG_SPLIT_NO_EMPTY) ?: [];
            $matches = [];
            foreach ($words as $word) {
                foreach ($terms as $index => $term) {
                    if (self::key($word) === self::key($term) || (! ctype_digit($word) && $this->equivalentWords($word, $term))) {
                        $matches[$index] = true;
                    }
                }
            }
            if (count($matches) >= count($words) || (count($terms) === 1 && count($matches) === 1)) {
                $terms = array_values(array_diff_key($terms, $matches));
            }
        }
        return $terms;
    }

    /** A raw fallback may recover an unambiguous, visibly offered quantity
     * even if the planning model omitted the filter completely. */
    public function inferVisibleQuantity(Category $category, array $terms): array
    {
        if ($terms === []) {
            return [];
        }
        $matches = [];
        foreach ($this->sidebarGroups($category) as $group) {
            if ($group['key'] === 'brand') {
                continue;
            }
            $profile = $this->groupProfile($category, $group);
            if ($this->isCoverageGroup($group)) {
                for ($offset = 0; $offset < count($terms); $offset++) {
                    for ($length = min(3, count($terms) - $offset); $length >= 1; $length--) {
                        $phrase = implode(' ', array_slice($terms, $offset, $length));
                        $amount = $this->areaScalar($phrase, false);
                        if ($amount !== null) {
                            $matches[$group['key'].':area:'.$amount] = ['attribute' => $group['key'], 'value' => $amount.' მ²'];
                            break;
                        }
                    }
                }
                // A scalar is not itself a catalogue interval label.
                continue;
            }
            $bands = $this->quantityBands($group);
            $scalar = false;
            if ($bands !== []) {
                for ($offset = 0; $offset < count($terms); $offset++) {
                    for ($length = min(3, count($terms) - $offset); $length >= 1; $length--) {
                        $phrase = implode(' ', array_slice($terms, $offset, $length));
                        if (($quantity = $this->requestedQuantity($bands, $profile, $phrase, false)) !== null) {
                            $matches[$group['key'].':quantity:'.$quantity['low']] = ['attribute' => $group['key'], 'value' => $phrase];
                            $scalar = true;
                            break;
                        }
                    }
                }
            }
            if ($scalar) {
                continue;
            }
            foreach ($group['items'] as $item) {
                for ($offset = 0; $offset < count($terms); $offset++) {
                    for ($length = 1; $length <= min(3, count($terms) - $offset); $length++) {
                        $phrase = implode(' ', array_slice($terms, $offset, $length));
                        if (! preg_match('/^\d[\d.,]*\s*[- ]?\s*\pL/u', $phrase) || ! $this->equivalentValue($phrase, $item['label'], $profile)) {
                            continue;
                        }
                        $matches[$group['key'].':'.$item['code']] = ['attribute' => $group['key'], 'value' => $item['code']];
                    }
                }
            }
        }
        return count($matches) === 1 ? [reset($matches)] : [];
    }

    private function sidebarGroups(Category $category, array $picked = []): array
    {
        ksort($picked);
        // Catalog::listing exposes dependent groups only after their parent
        // value is picked, just as the live storefront does.
        $key = $category->id.'|'.hash('sha256', serialize($picked));
        return $this->sidebar[$key] ??= Catalog::listing($category, $picked)['groups'];
    }

    private function matchAttribute(Builder $attributes, string $attribute): void
    {
        $attributes->where(fn (Builder $q) => $q
            ->where(fn (Builder $codes) => $this->exact($codes, ['attributes.code'], $attribute))
            ->orWhereHas('translations', fn (Builder $labels) => $this->exact($labels, ['name'], $attribute)));
    }

    private function exact(Builder $query, array $columns, string $value): void
    {
        $compact = self::key($value);
        $query->where(function (Builder $choices) use ($columns, $value, $compact): void {
            foreach ($columns as $column) {
                $choices->orWhere($column, $value);
                if ($compact !== '') {
                    $choices->orWhereRaw('LOWER(REPLACE(REPLACE(REPLACE('.$choices->getQuery()->getGrammar()->wrap($column).", ' ', ''), '-', ''), '_', '')) = ?", [$compact]);
                }
            }
        });
    }

    public static function text(?string $value, int $limit = 100): string
    {
        $text = preg_replace('~<(?:script|style)\b[^>]*>.*?</(?:script|style)>~isu', ' ', (string) $value) ?? '';
        $text = preg_replace('~<(?:br\s*/?|/?(?:p|li|div|tr|h[1-6]))(?:\s[^>]*)?>~iu', ' ', $text) ?? '';
        $text = html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace('~\s+~u', ' ', $text) ?? '';

        return mb_substr(trim($text), 0, $limit);
    }

    private static function key(?string $value): string
    {
        return mb_strtolower(str_replace([' ', '-', '_'], '', trim((string) $value)));
    }
}
