<?php

namespace App\Livewire\Admin\Orders\Concerns;

use App\Models\DeliveryCity;
use App\Models\Order;
use App\Models\OrderDelivery;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\User;
use App\Services\Delivery\DeliveryCalculator;
use App\Services\Delivery\OrderDeliveryManager;
use App\Services\Facebook\Pixel;
use App\Services\Orders\OrderDeliveryRoute;
use App\Services\Orders\OrderLines;
use App\Support\Catalog;
use App\Support\Figure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

/*
 | An order is read and corrected in the same place, so the page that shows it
 | carries its fields too. This lives apart from that page only because there
 | is a lot of it, not because it is used anywhere else.
 */
trait EditsOrder
{
    public string $name = '';

    public string $phone = '';

    public string $email = '';

    #[Locked]
    public string $delivery = 'courier';

    public ?int $cityId = null;

    public string $address = '';

    public string $completionAddress = '';

    public string $deliveryRoute = '';

    #[Locked]
    public string $savedAddress = '';

    #[Locked]
    public string $savedComment = '';

    #[Locked]
    public float $savedShipping = 0.0;

    #[Locked]
    public array $savedDetails = [];

    #[Locked]
    public array $savedQuantities = [];

    #[Locked]
    public array $savedPrices = [];

    public string $comment = '';

    public string $payment = '';

    public string $paymentBank = '';

    public ?string $shippingOverride = null;

    public array $qty = [];

    public array $agreed = [];

    public string $productSearch = '';

    /* The fields start as whatever the order already says, and are read back
       from it after every write so a correction never leaves a stale figure. */
    public function fillFromOrder(): void
    {
        $order = $this->order;

        $this->name = (string) $order->name;
        $this->phone = (string) $order->phone;
        $this->email = (string) $order->email;

        $this->delivery = $order->delivery ?: 'courier';
        $this->cityId = $order->delivery_city_id;
        $this->address = (string) $order->address;
        $this->completionAddress = $this->savedAddress = $this->address;
        $this->deliveryRoute = OrderDeliveryRoute::selectedFor($order);
        $this->comment = $this->savedComment = (string) $order->comment;
        $this->payment = (string) $order->payment;
        $this->paymentBank = (string) $order->payment_bank;

        $this->qty = [];
        $this->agreed = [];

        foreach ($order->items as $item) {
            if (! $item->product_id) {
                continue;
            }

            $this->qty[$item->product_id] = (int) $item->qty;
            $this->agreed[$item->product_id] = (float) $item->price;
        }

        $this->shippingOverride = (string) $order->shipping;
        $this->savedShipping = (float) $order->shipping;
        $this->savedDetails = [
            'name' => $this->name, 'phone' => $this->phone, 'email' => $this->email,
            'cityId' => $this->cityId, 'comment' => $this->comment,
        ];
        $this->savedQuantities = $this->qty;
        $this->savedPrices = $this->agreed;
    }

    public function updatedAddress(): void
    {
        $this->saveAddress();
    }

    /* Address changes also accompany completion and navigation. Saving the
       whole editor here would recreate items and change financial drafts. */
    public function saveAddress(): bool
    {
        Gate::authorize('admin');
        $actor = User::find(auth()->id());
        abort_unless($actor?->isStaff(), 403);

        $this->validateOnly('address', ['address' => ['nullable', 'string', 'max:255']]);

        if ($this->address !== $this->savedAddress && trim($this->address) === '') {
            throw ValidationException::withMessages(['address' => __('order_address.required')]);
        }

        $order = DB::transaction(function () use ($actor) {
            $order = Order::whereKey($this->order->id)->lockForUpdate()->firstOrFail();

            if ($this->delivery !== 'courier' || $order->delivery !== 'courier') {
                if ($this->address !== $this->savedAddress) {
                    throw ValidationException::withMessages(['address' => __('order_address.delivery_save_required')]);
                }

                return $order;
            }

            if ($this->address !== $this->savedAddress && ! $this->mayEdit($order)) {
                throw ValidationException::withMessages(['address' => __('admin.order_closed_for_edit')]);
            }

            $address = $this->addressForSave($order);

            if ((string) $address !== (string) $order->address) {
                if ($this->historical($order)) {
                    $order->fill(['address' => $address])->saveQuietly();
                    app(OrderDeliveryManager::class)->refreshClosedOrderDetails($order, $actor, ['address']);
                } else {
                    $order->update(['address' => $address]);
                }
                $order->events()->create([
                    'user_id' => auth()->id(),
                    'type' => 'note',
                    'note' => __('order_address.updated'),
                ]);
            }

            return $order;
        });

        $this->order = $order;
        if ($this->delivery === 'courier' && $order->delivery === 'courier') {
            if ($this->completionAddress === $this->savedAddress) {
                $this->completionAddress = (string) $order->address;
            }
            $this->address = (string) $order->address;
            $this->savedAddress = $this->address;
            $this->resetValidation('address');
        }

        return true;
    }

    protected function addressForSave(Order $order, string $field = 'address'): ?string
    {
        if ($this->delivery !== 'courier') {
            if ((string) $order->address !== $this->savedAddress) {
                throw ValidationException::withMessages(['address' => __('order_address.conflict')]);
            }

            return null;
        }

        $address = $this->{$field};
        // An untouched old tab must preserve an address corrected elsewhere.
        if ($address === $this->savedAddress) {
            return $order->address;
        }

        if ((string) $order->address !== $this->savedAddress
            && (string) $order->address !== $address) {
            throw ValidationException::withMessages([$field => __('order_address.conflict')]);
        }

        return $address;
    }

    /*
     | The rest of the editor is a draft until it is saved, but the way an
     | order is paid is not: the operator picks it and then presses "pay here"
     | or sends the link, and both of those are the order as it stands. So this
     | one field is written the moment it is chosen, and the link beneath it is
     | issued for the method that is now on the order.
     */
    public function updatedPayment(string $value): void
    {
        Gate::authorize('admin');
        if ($value === '' || $value === (string) $this->order->payment) {
            return;
        }

        if (! $this->paymentEditable()) {
            $this->payment = (string) $this->order->payment;

            $this->dispatch('toast', type: 'error', message: __('admin.order_closed_for_edit'));

            return;
        }

        if (! PaymentMethod::active()->where('code', $value)->exists()) {
            $this->payment = (string) $this->order->payment;

            return;
        }

        $was = (string) $this->order->payment;

        DB::transaction(function () use ($value) {
            $order = Order::whereKey($this->order->id)->lockForUpdate()->firstOrFail();
            abort_unless($this->mayEdit($order) && ! $this->historical($order), 403);
            $this->paymentBank = trim($this->paymentBank);
            $this->validate(['paymentBank' => [
                $value === 'transfer' && $order->status === Order::COMPLETED ? 'required' : 'nullable',
                'string', 'max:120',
            ]], ['paymentBank.required' => __('delivery.transfer_bank_required')]);
            $before = $order->payment_bank;
            $order->update([
                'payment' => $value,
                'payment_bank' => $value === 'transfer' ? ($this->paymentBank ?: null) : null,
            ]);
            $this->auditPaymentBankChange($order, $before);
            $this->order = $order;
        });
        if ($value !== 'transfer') {
            $this->paymentBank = '';
        }

        $this->order->events()->create([
            'user_id' => auth()->id(),
            'type' => 'payment',
            'note' => __('admin.order_payment_changed', [
                'from' => $this->methodName($was),
                'to' => $this->methodName($value),
            ]),
        ]);

        $this->order = $this->order->fresh(['items.product.images', 'events.user', 'user']);

        $this->dispatch('toast', message: __('admin.saved'));
    }

    /* The name is a translation, not a column, so the model is asked for it
       rather than the table. */
    protected function methodName(string $code): string
    {
        $method = PaymentMethod::withTranslation()->where('code', $code)->first();

        return (string) ($method?->name ?: $code);
    }

    protected function auditPaymentBankChange(Order $order, ?string $before): void
    {
        if ($before === $order->payment_bank) {
            return;
        }
        $order->events()->create([
            'user_id' => auth()->id(), 'type' => 'payment_bank',
            'note' => __('delivery.events.bank_updated', [
                'from' => $before ?: '—', 'to' => $order->payment_bank ?: '—',
            ]),
        ]);
    }

    public function editable(): bool
    {
        return $this->mayEdit($this->order);
    }

    // A completed order was already dispatched by staff. Only the actual owner,
    // not any user admitted by the broader admin-area gate, may edit it now.
    protected function mayEdit(Order $order): bool
    {
        if ($order->trashed() || ! auth()->user()?->isStaff()) {
            return false;
        }

        return auth()->user()->isAdmin() || (! $order->isArchived() && ! $this->historical($order));
    }

    // Historical handover/settlement facts are not editable through the general
    // order form. A closed record can still receive explicit metadata corrections.
    protected function historical(Order $order): bool
    {
        if ($order->status === Order::CANCELLED) {
            return true;
        }
        $delivery = Schema::hasTable('order_deliveries')
            ? OrderDelivery::where('order_id', $order->id)->first(['status', 'delivered_at']) : null;
        if ($delivery) {
            return in_array($delivery->status, [OrderDelivery::DELIVERED, OrderDelivery::CANCELLED], true)
                || $delivery->delivered_at !== null;
        }

        // A lost delivery snapshot is not permission to reopen a past handover.
        return $order->events()->where('type', 'delivery_delivered')->exists();
    }

    public function financialDetailsEditable(): bool
    {
        return $this->editable() && ! $this->historical($this->order);
    }

    public function paymentEditable(): bool
    {
        return $this->financialDetailsEditable();
    }

    public function found()
    {
        $term = trim($this->productSearch);

        if (mb_strlen($term) < 2 && ! ctype_digit($term)) {
            return collect();
        }

        /* The shop's own matching -- a name, a code, a brand, a brand typed in
           Georgian letters -- over everything that can go on an order. */
        return Catalog::forOrder($term);
    }

    public function add(int $id): void
    {
        abort_unless($this->financialDetailsEditable(), 403);
        $sellable = Product::whereKey($id)
            ->where('status', Product::STATUS_ACTIVE)
            ->where('is_preorder', false)
            ->exists();

        if (! $sellable) {
            $this->dispatch('toast', type: 'error', message: __('admin.product_not_sellable'));

            return;
        }

        $this->qty[$id] = ($this->qty[$id] ?? 0) + 1;
        $this->productSearch = '';
    }

    public function increment(int $id): void
    {
        abort_unless($this->financialDetailsEditable(), 403);
        if (isset($this->qty[$id])) {
            $this->qty[$id] = min(99, $this->qty[$id] + 1);
        }
    }

    public function decrement(int $id): void
    {
        abort_unless($this->financialDetailsEditable(), 403);
        if (! isset($this->qty[$id])) {
            return;
        }

        $this->qty[$id] > 1 ? $this->qty[$id]-- : $this->remove($id);
    }

    public function remove(int $id): void
    {
        abort_unless($this->financialDetailsEditable(), 403);
        unset($this->qty[$id]);
    }

    public function lines(): array
    {
        if (! $this->qty) {
            return [];
        }

        $products = Product::whereIn('id', array_keys($this->qty))
            ->with('brand')
            ->withTranslation()
            ->get()
            ->keyBy('id');

        $lines = [];

        foreach ($this->qty as $id => $qty) {
            $product = $products[$id] ?? null;

            if (! $product) {
                continue;
            }

            $price = $this->agreed[$id] ?? $product->sellingPrice();

            $lines[] = [
                'id' => $product->id,
                'sku' => $product->sku,
                'name' => product_title($product->brand?->name, $product->name),
                'price' => $price,
                'qty' => (int) $qty,
                'sum' => $price * (int) $qty,
                'today' => $product->sellingPrice(),
                'agreed' => isset($this->agreed[$id]),
                'stock' => (int) $product->stock,
            ];
        }

        return $lines;
    }

    public function subtotal(): float
    {
        return (float) array_sum(array_column($this->lines(), 'sum'));
    }

    public function shipping(): float
    {
        if ($this->shippingOverride !== null && $this->shippingOverride !== '') {
            return round(Figure::amount($this->shippingOverride), 2);
        }

        if ($this->delivery === 'pickup') {
            return 0.0;
        }

        $city = $this->cityId ? DeliveryCity::active()->find($this->cityId) : null;

        if (! $city) {
            return 0.0;
        }

        $items = array_map(
            fn (array $line) => ['product_id' => $line['id'], 'qty' => $line['qty']],
            $this->lines(),
        );

        return app(DeliveryCalculator::class)->fee($city, app(OrderLines::class)->measured($items));
    }

    public function total(): float
    {
        return $this->subtotal() + $this->shipping();
    }

    /*
     | A delivery fee typed in but not yet saved goes with the payment all the
     | same. The pay page reads the order from the database, so an operator who
     | typed the fee and pressed "pay here" sent the customer to the old total.
     | Only the fee is carried: the rest of the form waits for "save".
     */
    public function carryShipping(): void
    {
        Gate::authorize('admin');
        if (! $this->paymentEditable() || $this->order->is_paid
            || $this->shippingOverride === null || trim((string) $this->shippingOverride) === '') {
            return;
        }

        $this->shippingOverride = Figure::typed($this->shippingOverride);

        $this->validate(['shippingOverride' => ['nullable', 'numeric', 'min:0']]);

        $shipping = round((float) $this->shippingOverride, 2);
        $was = (float) $this->order->shipping;

        if (abs($shipping - $was) < 0.005) {
            return;
        }

        $changed = DB::transaction(function () use ($shipping, &$was) {
            $order = Order::whereKey($this->order->id)->lockForUpdate()->firstOrFail();
            abort_unless($this->mayEdit($order) && ! $this->historical($order), 403);
            if ($order->is_paid) {
                return false;
            }
            $was = (float) $order->shipping;
            if (abs($shipping - $was) < 0.005) {
                return false;
            }
            $order->update([
                'shipping' => $shipping,
                'total' => round((float) $order->subtotal + $shipping, 2),
            ]);
            $this->order = $order;

            return true;
        });
        if (! $changed) {
            return;
        }
        $this->savedShipping = $shipping;

        $this->order->events()->create([
            'user_id' => auth()->id(),
            'type' => 'note',
            'note' => __('admin.order_shipping_carried', ['was' => money($was), 'now' => money($shipping)]),
        ]);

        app(Pixel::class)->refreshAfterEdit($this->order);
    }

    public function recalculateShipping(): void
    {
        abort_unless($this->financialDetailsEditable(), 403);
        $this->shippingOverride = null;
    }

    public function save(): void
    {
        Gate::authorize('admin');
        if (! $this->editable()) {
            $this->dispatch('toast', type: 'error', message: __('admin.order_closed_for_edit'));

            return;
        }

        if ($this->historical($this->order)) {
            $this->saveHistoricalDetails();

            return;
        }

        $this->shippingOverride = Figure::typed($this->shippingOverride);

        $this->validate([
            'name' => ['required', 'string', 'max:120'],
            'phone' => ['required', 'string', 'max:40'],
            'email' => ['nullable', 'email', 'max:120'],
            'delivery' => ['required', 'in:courier,pickup'],
            'cityId' => ['nullable', 'exists:delivery_cities,id'],
            'address' => ['nullable', 'string', 'max:255'],
            'comment' => ['nullable', 'string', 'max:1000'],
            'payment' => ['required', 'string', 'exists:payment_methods,code'],
            'paymentBank' => ['nullable', 'string', 'max:120'],
            'shippingOverride' => ['nullable', 'numeric', 'min:0'],
        ]);

        if (! $this->lines()) {
            $this->addError('qty', __('admin.order_needs_an_item'));

            return;
        }

        $was = (float) $this->order->total;

        DB::transaction(function () {
            $order = Order::whereKey($this->order->id)->lockForUpdate()->firstOrFail();

            if (! $this->mayEdit($order) || $this->historical($order)) {
                throw ValidationException::withMessages(['address' => __('admin.order_closed_for_edit')]);
            }

            $address = $this->addressForSave($order);
            $this->paymentBank = trim($this->paymentBank);
            if ($this->payment === 'transfer' && $order->status === Order::COMPLETED
                && ($order->payment !== 'transfer' || filled($order->payment_bank))) {
                $this->validate(['paymentBank' => ['required', 'string', 'max:120']], [
                    'paymentBank.required' => __('delivery.transfer_bank_required'),
                ]);
            }
            $beforeBank = $order->payment_bank;

            $lines = $this->lines();
            $shipping = $this->shipping();
            $subtotal = (float) array_sum(array_column($lines, 'sum'));

            // Do not regenerate item IDs when an administrator only corrects
            // customer details on a completed delivery awaiting its handover.
            if ($order->status !== Order::COMPLETED || $this->qty != $this->savedQuantities || $this->agreed != $this->savedPrices) {
                $this->moveSales($order);
                $order->items()->delete();

                $order->items()->createMany(array_map(fn (array $line) => [
                    'product_id' => $line['id'],
                    'sku' => $line['sku'],
                    'name' => $line['name'],
                    'price' => $line['price'],
                    'qty' => $line['qty'],
                    'sum' => $line['sum'],
                ], $lines));
            } else {
                $subtotal = (float) $order->subtotal;
            }

            /* A quick order carries a telephone number and nothing else, so
               there is no city to write until somebody rings back and asks.
               Without one the courier fee stays whatever it was. */
            $city = $this->delivery === 'courier' && $this->cityId
                ? DeliveryCity::withTranslation()->find($this->cityId)
                : null;

            $order->update([
                'name' => $this->name,
                'phone' => $this->phone,
                'email' => $this->email ?: null,
                'delivery_city_id' => $city?->id,
                'city' => $city?->name,
                'address' => $address,
                'comment' => $this->comment ?: null,
                'payment' => $this->payment,
                'payment_bank' => $this->payment === 'transfer' ? ($this->paymentBank ?: null) : null,
                'subtotal' => $subtotal,
                'shipping' => $shipping,
                'total' => $subtotal + $shipping,
            ]);
            $this->auditPaymentBankChange($order, $beforeBank);

            $this->order = $order;
        });

        $this->order->events()->create([
            'user_id' => auth()->id(),
            'type' => 'note',
            'note' => __('admin.order_edited', [
                'name' => auth()->user()?->name ?? '—',
                'was' => money($was),
                'now' => money($this->order->total),
            ]),
        ]);

        /* What Meta is told about must be the order as corrected, so the
           frozen copy goes while nothing has been sent yet. */
        app(Pixel::class)->refreshAfterEdit($this->order);

        $this->order = $this->order->fresh(['items.product.images', 'events.user', 'user']);
        $this->fillFromOrder();

        $this->dispatch('toast', message: __('admin.saved'));
    }

    private function saveHistoricalDetails(): void
    {
        Gate::authorize('owner');
        $actor = User::findOrFail(auth()->id());
        abort_unless($actor->isAdmin(), 403);
        $this->validate([
            'name' => ['required', 'string', 'max:120'],
            'phone' => ['required', 'string', 'max:40'],
            'email' => ['nullable', 'email', 'max:120'],
            'cityId' => ['nullable', 'exists:delivery_cities,id'],
            'address' => ['nullable', 'string', 'max:255'],
            'comment' => ['nullable', 'string', 'max:1000'],
        ]);

        $this->order = DB::transaction(function () use ($actor) {
            $order = Order::whereKey($this->order->id)->lockForUpdate()->firstOrFail();
            abort_unless($this->historical($order), 422);
            $attributes = [];
            $columns = ['name' => 'name', 'phone' => 'phone', 'email' => 'email', 'comment' => 'comment', 'cityId' => 'delivery_city_id'];
            foreach ($columns as $field => $column) {
                $before = $this->savedDetails[$field] ?? null;
                $requested = $this->{$field};
                $current = $order->{$column};
                if ((string) $requested === (string) $before) {
                    continue;
                }
                if ((string) $current !== (string) $before && (string) $current !== (string) $requested) {
                    throw ValidationException::withMessages([$field => __('order_delivery_route.details_conflict')]);
                }
                $attributes[$column] = in_array($field, ['email', 'comment'], true) ? ($requested ?: null) : $requested;
            }
            if (array_key_exists('delivery_city_id', $attributes)) {
                $attributes['city'] = $this->cityId ? DeliveryCity::withTranslation()->find($this->cityId)?->name : null;
            }
            $attributes['address'] = $this->addressForSave($order);
            if ($this->address !== $this->savedAddress && trim($this->address) === '') {
                throw ValidationException::withMessages(['address' => __('order_address.required')]);
            }
            $order->fill($attributes);
            $changed = array_keys($order->getDirty());
            if ($changed !== []) {
                // Do not invoke the regular order observer/dispatch from a
                // correction of a previously delivered or cancelled order.
                $order->saveQuietly();
                app(OrderDeliveryManager::class)->refreshClosedOrderDetails($order, $actor, $changed);
                $order->events()->create([
                    'user_id' => $actor->id, 'type' => 'note',
                    'note' => __('admin.order_edited', [
                        'name' => $actor->name, 'was' => money($order->total), 'now' => money($order->total),
                    ]),
                ]);
            }

            return $order;
        });

        $this->order->refresh()->load(['items.product.images', 'events.user', 'user']);
        $this->fillFromOrder();
        $this->dispatch('toast', message: __('admin.saved'));
    }

    protected function moveSales(Order $order): void
    {
        $before = $order->items()->pluck('qty', 'product_id');

        foreach ($this->qty as $id => $qty) {
            $delta = (int) $qty - (int) ($before[$id] ?? 0);

            if ($delta > 0) {
                Product::whereKey($id)->increment('sales_count', $delta);
            } elseif ($delta < 0) {
                Product::whereKey($id)->decrement('sales_count', -$delta);
            }
        }

        foreach ($before as $id => $qty) {
            if (! isset($this->qty[$id])) {
                Product::whereKey($id)->decrement('sales_count', (int) $qty);
            }
        }
    }
}
