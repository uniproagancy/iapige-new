<?php

namespace App\Livewire;

use App\Models\Product;
use App\Services\Facebook\Pixel;
use App\Services\Wishlist;
use Livewire\Component;

class WishlistHeart extends Component
{
    public int $productId;

    public bool $on = false;

    public string $variant = 'card';

    public function mount(int $productId, string $variant = 'card'): void
    {
        $this->productId = $productId;
        $this->variant = $variant;
        $this->on = app(Wishlist::class)->has($productId);
    }

    public function toggle(): void
    {
        $wishlist = app(Wishlist::class);
        if (! $wishlist->available()) {
            $this->dispatch('open-auth');

            return;
        }
        $this->on = $wishlist->toggle($this->productId);
        $this->dispatch('wishlist-updated');

        if ($this->on && ($product = Product::withTranslation()->with('brand')->find($this->productId))) {
            $this->dispatch('pixel', app(Pixel::class)->addToWishlist([
                'id' => $product->id,
                'brand' => $product->brand?->name ?? '',
                'name' => $product->name,
                'price' => $product->sellingPrice(),
            ]));
        }
    }

    public function render()
    {
        return view('livewire.wishlist-heart');
    }
}
