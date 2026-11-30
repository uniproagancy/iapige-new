<?php

namespace App\Services\SalesChat;

use App\Models\Category;
use App\Models\Product;
use App\Models\Promotion;

/** Read the public shop, never the supplier's cost or private sales data. */
class SalesPromotions
{
    public function __construct(private readonly SalesCatalog $catalog = new SalesCatalog) {}

    /** The same current campaigns and counts the storefront exposes. */
    public function campaigns(): array
    {
        $cards = Promotion::live()->withTranslation()
            ->withCount(['products' => fn ($products) => $products->listable()])
            ->orderBy('sort_order')->orderBy('id')->get()
            ->filter(fn (Promotion $promotion) => $promotion->products_count > 0)
            ->map(fn (Promotion $promotion) => self::campaignCard($promotion))
            ->filter()->values()->all();

        if ($cards === []) {
            return [];
        }
        $departments = $this->departments(array_column($cards, 'id'));
        return array_map(function (array $card) use ($departments): array {
            $card['departments'] = array_map(fn (array $department) => $department + [
                'url' => route('promotion', ['slug' => $card['slug'], 'cat' => $department['id']]),
            ], $departments[$card['id']] ?? []);

            return $card;
        }, $cards);
    }

    /** The same root-department grouping as the public campaign pages. */
    private function departments(array $campaignIds): array
    {
        $counts = Product::query()->listable()
            ->join('promotion_product', 'promotion_product.product_id', '=', 'products.id')
            ->whereIntegerInRaw('promotion_product.promotion_id', $campaignIds)
            ->whereNotNull('products.category_id')
            ->selectRaw('promotion_product.promotion_id, products.category_id, count(*) as n')
            ->groupBy('promotion_product.promotion_id', 'products.category_id')->toBase()->get();
        $categories = Category::withTranslation()->get(['id', 'parent_id', 'is_active'])->keyBy('id');
        $totals = [];
        foreach ($counts as $row) {
            $root = (int) $row->category_id;
            for ($guard = 0; $guard < 12 && ($categories->get($root)?->parent_id); $guard++) {
                $root = (int) $categories->get($root)->parent_id;
            }
            $totals[$row->promotion_id][$root] = ($totals[$row->promotion_id][$root] ?? 0) + (int) $row->n;
        }
        $departments = [];
        foreach ($totals as $promotionId => $counts) {
            arsort($counts);
            foreach ($counts as $categoryId => $n) {
                $category = $categories->get($categoryId);
                if (! $category?->is_active || ($name = SalesCatalogFilters::text($category->name)) === '') {
                    continue;
                }
                $departments[$promotionId][] = ['id' => (int) $categoryId, 'name' => $name, 'count' => $n];
            }
        }

        return $departments;
    }

    public function allCard(): array
    {
        return [
            'id' => 0,
            'type' => 'promotion',
            'slug' => '',
            'name' => __('promo.all'),
            'url' => route('promotions'),
            'subtitle' => __('promo.all_lead'),
        ];
    }

    /**
     * A requested campaign must really be live and visible. Never substitute
     * a different campaign or regular-priced catalog products for its items.
     *
     * @return array{cards:array,campaign:?array,campaign_found:bool}
     */
    public function find(string $query, ?int $maxPrice, array $filters = [], ?int $minPrice = null, ?string $sort = null, ?string $campaignSlug = null): array
    {
        $campaign = null;
        if ($campaignSlug !== null && $campaignSlug !== '') {
            $campaign = collect($this->campaigns())->firstWhere('slug', $campaignSlug);
            if ($campaign === null) {
                return ['cards' => [], 'campaign' => null, 'campaign_found' => false];
            }
        }

        // Sales-purpose words are not product names. The caller passes model,
        // brand, category and attributes separately from promotional intent.
        $query = trim((string) preg_replace(
            '/(?<![\p{L}\p{N}])(?:აქცი(?:ა|აში|აზე|ები|ებში|ებზე|ების)|სააქციო|ფასდაკლებ(?:ა|აში|აზე|ები|ებში|ებზე|ების|ული)|შეთავაზებ(?:ა|აში|აზე|ები|ებში|ებზე|ების)|promotions?|discounts?|offers?|deals?|on sale|discounted)(?![\p{L}\p{N}])/iu',
            ' ',
            $query,
        ));

        return [
            'cards' => $this->catalog->promotionProducts($query, $maxPrice, $filters, $minPrice, $sort, $campaign['id'] ?? null),
            'campaign' => $campaign,
            'campaign_found' => true,
        ];
    }

    public static function campaignCard(Promotion $promotion): ?array
    {
        $slug = $promotion->urlKey();
        $name = SalesCatalogFilters::text($promotion->title ?: $promotion->code, 200);
        if ($name === '' || preg_match('/^[\p{L}\p{N}][\p{L}\p{N}._~-]*$/uD', $slug) !== 1) {
            return null;
        }

        $card = [
            'id' => (int) $promotion->id,
            'type' => 'promotion',
            'slug' => $slug,
            'name' => $name,
            'url' => route('promotion', $slug),
            'subtitle' => SalesCatalogFilters::text($promotion->subtitle, 300),
            'badge' => SalesCatalogFilters::text($promotion->badge, 40),
            'ends_at' => $promotion->ends_at?->toIso8601String(),
        ];
        if (isset($promotion->products_count)) {
            $card['count'] = (int) $promotion->products_count;
        }

        return $card;
    }

    /** Exactly the selling, struck-through and percentage logic in Catalog::card. */
    public static function discountDetails(Product $product): array
    {
        $promo = $product->promoPrice();
        $current = $promo ?? (float) $product->price;
        $old = $promo !== null ? (float) $product->price : (float) ($product->old_price ?: 0);
        if ($current <= 0 || $old <= $current) {
            return [];
        }

        $money = fn (float $amount): string => money($amount, floor($amount) === $amount ? 0 : 2);

        return [
            'old_price_text' => $money($old),
            'discount_percent' => (int) round((1 - $current / $old) * 100),
            'saving_text' => $money($old - $current),
        ];
    }
}
