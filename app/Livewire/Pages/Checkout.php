<?php

namespace App\Livewire\Pages;

use App\Jobs\SendSmsJob;
use App\Livewire\Concerns\SendsToBank;
use App\Models\Cart as CartModel;
use App\Models\DeliveryCity;
use App\Models\Order;
use App\Models\OrderPixelData;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\UserAddress;
use App\Services\Cart;
use App\Services\Facebook\Pixel;
use App\Services\Orders\OrderLines;
use App\Services\Payments\PaymentManager;
use App\Services\SmsMarketingConsent;
use App\Support\Catalog;
use App\Support\Phone;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Url;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Validate;
use Livewire\Component;
use RuntimeException;

class Checkout extends Component
{
    use SendsToBank;

    #[Validate('required|string|min:2|max:80')]
    public string $name = '';

    #[Validate('required|string|min:9|max:32')]
    public string $phone = '';

    #[Validate('boolean')]
    public bool $smsMarketingConsent = false;

    #[Locked]
    public ?string $smsMarketingPhone = null;

    #[Validate('nullable|email|max:120')]
    public string $email = '';

    public ?int $cityId = null;

    #[Validate('required|string|min:5|max:160')]
    public string $address = '';

    public string $comment = '';

    #[Validate('required|string|exists:payment_methods,code')]
    public string $payment = '';

    public bool $saveAddress = true;

    public ?int $addressId = null;

    public ?string $placedNumber = null;

    #[Url(as: 'product', except: null)]
    public ?int $productId = null;

    #[Url(as: 'qty', except: 1)]
    public int $qty = 1;

    public bool $buyNow = false;

    public function updatedSmsMarketingConsent(bool $value): void
    {
        // Use the explicit update value so phone+checkbox in one request is order independent.
        $this->smsMarketingConsent = $value;
        $this->smsMarketingPhone = $value ? Phone::dial($this->phone) : null;
    }

    public function updatedPhone(): void
    {
        if ($this->smsMarketingPhone !== null && Phone::dial($this->phone) !== $this->smsMarketingPhone) {
            $this->smsMarketingConsent = false;
            $this->smsMarketingPhone = null;
        }
    }

    protected function hasSmsMarketingConsentFor(string $phone): bool
    {
        return $this->smsMarketingConsent && $this->smsMarketingPhone !== null
            && Phone::dial($phone) === $this->smsMarketingPhone;
    }

    public function mount(): void
    {
        $this->qty = max(1, min(99, $this->qty));
        $this->buyNow = $this->productId !== null;

        if ($this->buyNow && ! Product::active()->whereKey($this->productId)->where('is_preorder', false)->exists()) {
            $this->buyNow = false;
            $this->productId = null;
        }

        if (! $this->buyNow && app(Cart::class)->count() === 0) {
            $this->redirect($this->lastPlacedUrl() ?? route('catalog'), navigate: false);

            return;
        }

        if ($user = Auth::user()) {
            $this->name = (string) $user->name;
            $this->phone = (string) ($user->phone ?? '');
            $this->email = (string) $user->email;

            $this->fillFromDefaultAddress();
        }

        $this->payment = $this->payment ?: (string) (PaymentMethod::active()->value('code') ?? 'cash');

        $this->trackCheckoutStarted();
    }

    protected function lastPlacedUrl(): ?string
    {
        $placed = array_filter((array) session('placed_orders', []));

        if (! $placed) {
            return null;
        }

        $number = Order::whereKey(end($placed))->value('number');

        return $number ? route('order', $number) : null;
    }

    protected function snapshotForPixel(Order $order): OrderPixelData
    {
        $pixel = app(Pixel::class);
        $browser = $pixel->browserData();

        return OrderPixelData::firstOrCreate(['order_id' => $order->id], [
            'event_id' => Pixel::eventId('pu'),
            'fbp' => $browser['fbp'] ?? null,
            'fbc' => $browser['fbc'] ?? null,
            'ip' => $browser['client_ip_address'] ?? null,
            'user_agent' => $browser['client_user_agent'] ?? null,
            'source_url' => route('order', $order->number),
            'consented' => $pixel->consented(),
            'external_id' => (string) ($order->user_id ?: $order->number),
        ]);
    }

    protected function trackCheckoutStarted(): void
    {
        $lines = $this->lines();

        if (! $lines) {
            return;
        }

        $pixel = app(Pixel::class);

        $subtotal = array_sum(array_column($lines, 'sum'));

        $this->dispatch('pixel', $pixel->initiateCheckout($lines, $subtotal + $this->shipping()));
    }

    protected function fillFromDefaultAddress(): void
    {
        $address = UserAddress::where('user_id', Auth::id())
            ->orderByDesc('is_default')
            ->first();

        if (! $address) {
            return;
        }

        $this->addressId = $address->id;
        $this->cityId = $address->city_id;
        $this->address = (string) $address->address;
        $this->comment = (string) $address->note;

        if ($address->name) {
            $this->name = $address->name;
        }

        if ($address->phone) {
            $this->phone = $address->phone;
        }
    }

    public function useAddress(int $id): void
    {
        $address = UserAddress::where('user_id', Auth::id())->find($id);

        if (! $address) {
            return;
        }

        $this->addressId = $address->id;
        $this->cityId = $address->city_id;
        $this->address = (string) $address->address;
        $this->comment = (string) $address->note;
        $this->name = $address->name ?: $this->name;
        $this->phone = $address->phone ?: $this->phone;
        $this->updatedPhone();
    }

    protected function deliveryCity(): ?DeliveryCity
    {
        return $this->cityId ? DeliveryCity::active()->find($this->cityId) : null;
    }

    public function shipping(): float
    {
        return 0.0;
    }

    protected function method(): ?PaymentMethod
    {
        return PaymentMethod::active()->where('code', $this->payment)->first();
    }

    protected function driverFor(): ?string
    {
        return $this->method()?->driver;
    }

    /* An online method with no working driver would take the shopper to the
       order page without a word, so it is not offered in the first place. */
    protected function canRun(PaymentMethod $method): bool
    {
        if (! $method->is_online) {
            return true;
        }

        return $method->driver && app(PaymentManager::class)->has($method->driver);
    }

    public function isOnline(): bool
    {
        $method = $this->method();

        return $method
            && $method->is_online
            && $method->driver
            && app(PaymentManager::class)->has($method->driver);
    }

    public function isInstallment(): bool
    {
        return $this->driverFor() === 'bog-installment';
    }

    /* The form is taller than the screen, so a complaint about the name was
       raised while the shopper was still looking at the submit button. */
    protected function pointAt(string $field): void
    {
        $this->dispatch('form-error', field: $field);
    }

    public function place()
    {
        try {
            $this->validate();
        } catch (ValidationException $e) {
            $this->pointAt((string) array_key_first($e->errors()));

            throw $e;
        }

        $throttle = 'checkout:'.request()->ip();

        if (RateLimiter::tooManyAttempts($throttle, 10)) {
            $this->dispatch('toast', message: __('checkout.too_many'), type: 'error');

            return null;
        }

        if (! $this->method()) {
            $this->addError('payment', __('checkout.payment_unavailable'));
            $this->pointAt('payment');

            return null;
        }

        $lines = $this->lines();

        if (! $lines) {
            return $this->redirect(route('catalog'), navigate: false);
        }

        if ($short = $this->belowMinimum($lines)) {
            $this->dispatch('toast', message: $short, type: 'error');

            return null;
        }

        try {
            $order = DB::transaction(fn () => $this->createOrder($lines));
            app(SmsMarketingConsent::class)->recordSafely($order->phone, $this->hasSmsMarketingConsentFor($order->phone),
                'checkout', 'order:'.$order->id, Auth::id());
        } catch (RuntimeException $e) {
            $this->dispatch('toast', message: $e->getMessage(), type: 'error');

            return null;
        }

        if (! $this->buyNow) {
            app(Cart::class)->clear();
        }

        RateLimiter::hit($throttle, 3600);

        session()->push('placed_orders', $order->id);
        $this->placedNumber = $order->number;

        SendSmsJob::dispatch($order->phone, __('sms.order_placed', [
            'number' => $order->number,
            'total' => money($order->total),
        ]));

        $this->snapshotForPixel($order);

        if ($this->isOnline()) {

            return $this->sendToBank($order, $this->method());
        }

        session()->flash('toast', __('checkout.placed', ['number' => $order->number]));

        return $this->redirect(route('order', $order->number), navigate: false);
    }

    /* The shop can set a floor under what it is worth sending a courier for.
       Zero, the default, lets everything through. */
    public static function minimumOrder(): float
    {
        return (float) config('shop.min_order', 0);
    }

    protected function belowMinimum(array $lines): ?string
    {
        $minimum = self::minimumOrder();

        if ($minimum <= 0) {
            return null;
        }

        $subtotal = array_sum(array_column($lines, 'sum'));

        if ($subtotal >= $minimum) {
            return null;
        }

        return __('checkout.min_order', [
            'minimum' => money($minimum),
            'short' => money($minimum - $subtotal),
        ]);
    }

    protected function createOrder(array $lines): Order
    {
        $priced = app(OrderLines::class)->price($lines);

        $items = $priced['items'];
        $subtotal = $priced['subtotal'];
        $shipping = $this->shipping();

        $order = Order::create([
            'number' => Order::nextNumber(),
            'user_id' => Auth::id(),
            'cart_id' => $this->openCartId(),
            'name' => $this->name,
            'phone' => $this->phone,
            'email' => $this->email ?: null,
            'delivery' => 'courier',
            'delivery_city_id' => $this->cityId,
            'city' => $this->deliveryCity()?->name,
            'address' => $this->address,
            'comment' => $this->comment ?: null,
            'payment' => $this->payment,
            'payment_status' => 'pending',
            'is_paid' => false,
            'subtotal' => $subtotal,
            'shipping' => $shipping,
            'total' => $subtotal + $shipping,
        ]);

        app(OrderLines::class)->attach($order, $items);

        $order->events()->create([
            'user_id' => Auth::id(),
            'type' => 'status',
            'to' => 'new',
            'note' => __('order.placed_by_customer'),
        ]);

        if ($order->cart_id) {
            CartModel::whereKey($order->cart_id)->update(['status' => 'ordered']);
        }

        if (Auth::check() && $this->saveAddress) {
            $this->storeAddress();
        }

        return $order;
    }

    protected function openCartId(): ?int
    {
        return CartModel::where('status', 'open')
            ->when(
                Auth::check(),
                fn ($q) => $q->where('user_id', Auth::id()),
                fn ($q) => $q->where('session_id', session()->getId()),
            )
            ->value('id');
    }

    protected function storeAddress(): void
    {
        $address = UserAddress::updateOrCreate(
            [
                'user_id' => Auth::id(),
                'city_id' => $this->cityId,
                'address' => $this->address,
            ],
            [
                'name' => $this->name,
                'phone' => $this->phone,
                'note' => $this->comment ?: null,
            ],
        );

        if (! UserAddress::where('user_id', Auth::id())->where('is_default', true)->exists()) {
            $address->makeDefault();
        }
    }

    protected function lines(): array
    {
        if (! $this->buyNow) {
            return app(Cart::class)->lines();
        }

        $product = Catalog::productQuery()->findOrFail($this->productId);
        $card = Catalog::card($product);

        return [[
            'id' => $product->id,
            'name' => product_title($card['brand'], $card['name']),
            'cat' => $card['cat'],
            'img' => $card['thumb'],
            'price' => $price = $product->sellingPrice(),
            'qty' => $this->qty,
            'sum' => $price * $this->qty,
            'weight' => $product->weight,
            'length' => $product->length,
            'width' => $product->width,
            'height' => $product->height,
            'is_bulky' => (bool) $product->is_bulky,
        ]];
    }

    public function increment(): void
    {
        if ($this->buyNow) {
            $this->qty = min(99, $this->qty + 1);
        }
    }

    public function decrement(): void
    {
        if ($this->buyNow) {
            $this->qty = max(1, $this->qty - 1);
        }
    }

    public function render()
    {
        $lines = $this->lines();
        $subtotal = array_sum(array_column($lines, 'sum'));
        $shipping = $this->shipping();
        $total = $subtotal + $shipping;

        return view('livewire.pages.checkout', [
            'lines' => $lines,
            'subtotal' => $subtotal,
            'shipping' => $shipping,
            'total' => $total,
            'minimum' => self::minimumOrder(),
            'short' => $this->belowMinimum($lines),
            'methods' => PaymentMethod::active()->withTranslation()->get()
                ->filter(fn (PaymentMethod $m) => $m->fitsTotal($total) && $this->canRun($m))
                ->values(),
            'addresses' => Auth::check()
                ? UserAddress::where('user_id', Auth::id())->with('city')->orderByDesc('is_default')->get()
                : collect(),
        ])->extends('layouts.app', [
            'page' => 'checkout',
            'nav' => 'catalog',
            'tab' => '',
            'pageCss' => 'checkout',
            'pageJs' => 'checkout',
            'title' => __('checkout.title').' — IAPI.GE',

            'seo' => ['robots' => 'noindex, nofollow'],
        ])->section('content');
    }
}
