<?php

namespace App\Livewire\Admin\Deliveries;

use App\Models\Order;
use App\Models\OrderDelivery;
use App\Models\OrderDeliveryItem;
use App\Models\OrderEvent;
use App\Models\PaymentMethod;
use App\Models\ProductOffer;
use App\Models\Supplier;
use App\Models\User;
use App\Services\Accounting\CourierCashReport;
use App\Services\Delivery\OrderDeliveryManager;
use App\Services\Delivery\SupplierItemCodes;
use App\Services\Delivery\SupplierItemIdentity;
use App\Services\Orders\OrderRestorer;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;
use Livewire\Component;

class Index extends Component
{
    private const HISTORY_BATCH_SIZE = 50;

    private const DELIVERY_ACTION_MODALS = ['picked-up', 'delivered', 'cash-delivered', 'cash-received'];

    #[Url(as: 'q', except: '')]
    public string $search = '';

    #[Url(except: '')]
    public string $date = '';

    #[Url(except: 'all')]
    public string $status = 'all';

    #[Url(except: '')]
    public string $operator = '';

    #[Url(except: false)]
    public bool $allDates = false;

    /* Sits on top of the status tabs rather than among them: a regional
       order is still new, delivered or cancelled like any other. */
    #[Url(except: false)]
    public bool $regional = false;

    #[Locked]
    public string $pickupFilter = '';

    #[Locked]
    public string $routeFilter = '';

    #[Locked]
    public bool $cashOnly = false;

    #[Locked]
    public int $historyLimit = self::HISTORY_BATCH_SIZE;

    #[Locked]
    public bool $courierPreview = false;

    #[Locked]
    public ?int $activeId = null;

    #[Locked]
    public string $modal = '';

    #[Locked]
    public ?int $expectedCashAmount = null;

    #[Locked]
    public ?string $correctionVersion = null;

    #[Locked]
    public ?string $editRouteAtOpen = null;

    public string $correctionTarget = 'not_picked_up';

    public array $form = [];

    public array $itemForms = [];

    public array $nativeSkuForms = [];

    #[Locked]
    public array $nativeSkuHashes = [];

    #[Locked]
    public ?int $nativeSkuSavedItemId = null;

    public string $newDate = '';

    public string $reason = '';

    public array $workingDays = [];

    public function mount(): void
    {
        $this->courierPreview = request()->routeIs('admin.deliveries.courier-preview');
        $user = $this->actor();
        if ($this->regional && ($this->courierPreview || $user->isCourier())) {
            $this->setRouteFilter('postal');
        } elseif ($this->regional && $this->status === 'all' && trim($this->search) === '') {
            $this->status = 'active';
        }
        if (! $this->validDate($this->date)) {
            $this->date = $this->manager()->nextDate();
        }
        if (trim($this->search) !== '') {
            $this->updatedSearch();
        }
    }

    protected function actor(): User
    {
        $user = auth()->user();
        abort_unless($user && ($user->isStaff() || $user->isCourier()), 403);
        abort_if($this->courierPreview && ! $user->isAdmin(), 403);

        return $user;
    }

    protected function staff(): User
    {
        $user = $this->actor();
        abort_unless($user->isStaff() && ! $this->courierPreview, 403);

        return $user;
    }

    protected function manager(): OrderDeliveryManager
    {
        return app(OrderDeliveryManager::class);
    }

    protected function validDate(string $date): bool
    {
        return Validator::make(['date' => $date], ['date' => 'required|date_format:Y-m-d'])->passes();
    }

    public function updatedSearch(): void
    {
        $this->search = mb_substr($this->search, 0, 100);
        if (trim($this->search) !== '') {
            $this->allDates = true;
            $this->status = 'all';
        }
        $this->reset('historyLimit');
    }

    public function updatedDate(): void
    {
        $this->validateOnly('date', ['date' => 'required|date_format:Y-m-d']);
        $this->allDates = false;
        $this->reset('historyLimit');
    }

    public function updatedAllDates(): void
    {
        $this->reset('historyLimit');
    }

    public function updatedOperator(): void
    {
        $this->staff();
        $this->reset('historyLimit');
    }

    public function loadMoreHistory(): void
    {
        $this->actor();
        if ($this->allDates) {
            $this->historyLimit += self::HISTORY_BATCH_SIZE;
        }
    }

    public function toggleRegional(): void
    {
        $user = $this->actor();
        $this->regional = ! $this->regional;
        if ($this->regional && $user->isStaff() && ! $this->courierPreview
            && $this->status === 'all' && $this->pickupFilter !== 'picked_up') {
            $this->status = 'active';
        }
        $this->reset('historyLimit');
    }

    public function setPickupFilter(string $filter): void
    {
        $user = $this->actor();
        abort_unless($this->courierPreview || $user->isCourier(), 403);
        abort_unless(in_array($filter, ['', 'waiting', 'picked_up'], true), 422);

        $this->pickupFilter = $filter;
        if ($filter === 'waiting' && ! in_array($this->status, ['all', 'active'], true)) {
            $this->status = 'active';
        } elseif ($filter === 'picked_up' && $this->status === 'active') {
            // The explicit pickup-history view includes orders already handed over.
            $this->status = 'all';
        }
        $this->reset('historyLimit');
    }

    public function setRouteFilter(string $filter): void
    {
        $user = $this->actor();
        abort_unless($this->courierPreview || $user->isCourier(), 403);
        abort_unless(in_array($filter, ['', 'courier', 'postal'], true), 422);

        $this->routeFilter = $filter;
        $this->regional = false;
        if ($filter !== '' && $this->status === 'all' && $this->pickupFilter !== 'picked_up') {
            $this->status = 'active';
        }
        $this->reset('historyLimit');
    }

    public function toggleCashOnly(): void
    {
        abort_unless($this->actor()->isAdmin() && ! $this->courierPreview, 403);
        $this->cashOnly = ! $this->cashOnly;
        $this->reset('historyLimit');
    }

    public function setStatus(string $status): void
    {
        $this->actor();
        abort_unless(in_array($status, ['active', 'held', 'delivered', 'cancelled', 'all'], true), 422);
        $this->status = $status;
        if ($this->pickupFilter === 'waiting' && ! in_array($status, ['all', 'active'], true)) {
            $this->pickupFilter = '';
        }
        $this->reset('historyLimit');
    }

    public function shiftDate(int $direction): void
    {
        $this->actor();
        abort_unless(in_array($direction, [-1, 1], true), 422);
        $this->validateOnly('date', ['date' => 'required|date_format:Y-m-d']);
        $date = CarbonImmutable::parse($this->date, 'Asia/Tbilisi');
        $days = $this->pickupFilter === 'picked_up' ? range(0, 6) : $this->manager()->weekdays();
        for ($step = 0; $step < 7; $step++) {
            $date = $date->addDays($direction);
            if (in_array($date->dayOfWeek, $days, true)) {
                break;
            }
        }
        $this->date = $date->toDateString();
        $this->allDates = false;
        $this->reset('historyLimit');
    }

    protected function baseQuery(bool $byRegion = true): Builder
    {
        $user = $this->actor();
        $term = mb_substr(trim($this->search), 0, 100);
        $digits = preg_replace('/\D/', '', $term);
        $courierFilters = $this->courierPreview || $user->isCourier();
        $pickedUp = $courierFilters && $this->pickupFilter === 'picked_up';

        return OrderDelivery::query()->visibleTo($user)
            ->when($this->courierPreview, fn (Builder $query) => $query->forCourierBoard())
            ->when($this->cashOnly && $user->isAdmin() && ! $this->courierPreview, fn (Builder $query) => $query->where('payment', 'cash'))
            ->when($byRegion && $this->regional, fn (Builder $query) => $query->whereHas('order', fn ($order) => $order->where('is_regional', true)))
            ->when($courierFilters && $this->routeFilter !== '', fn (Builder $query) => $query
                ->whereHas('order', fn (Builder $order) => $order->where('is_regional', $this->routeFilter === 'postal')))
            ->when($courierFilters && $this->pickupFilter === 'waiting', fn (Builder $query) => $query->ready()->whereNull('picked_up_at'))
            ->when($pickedUp, fn (Builder $query) => $query->whereNotNull('picked_up_at'))
            ->when(! $this->allDates && $this->validDate($this->date), function (Builder $query) use ($pickedUp) {
                if (! $pickedUp) {
                    return $query->whereDate('delivery_date', $this->date);
                }

                $day = CarbonImmutable::parse($this->date, 'Asia/Tbilisi')->startOfDay();
                $storageZone = config('app.timezone', 'UTC');

                return $query->where('picked_up_at', '>=', $day->setTimezone($storageZone))
                    ->where('picked_up_at', '<', $day->addDay()->setTimezone($storageZone));
            })
            ->when($this->operator !== '' && $user->isStaff() && ! $this->courierPreview, fn (Builder $query) => $query
                ->whereHas('order.completedBy', fn (Builder $completion) => $completion
                    ->where('order_events.user_id', (int) $this->operator)))
            ->when($term !== '', function ($q) use ($term, $digits) {
                $q->where(function ($search) use ($term, $digits) {
                    $search->where('name', 'like', '%'.$term.'%')
                        ->orWhere('phone', 'like', '%'.$term.'%')
                        ->orWhereHas('order', fn ($order) => $order->where('number', 'like', '%'.$term.'%'))
                        ->orWhereHas('items', fn (Builder $items) => $items->where(fn (Builder $item) => $item
                            ->where('name', 'like', '%'.$term.'%')
                            ->orWhere('sku', 'like', '%'.$term.'%')
                            ->orWhere('supplier_sku', 'like', '%'.$term.'%')
                            ->orWhere('supplier_name', 'like', '%'.$term.'%')));
                    if ($digits !== '' && preg_match('/^[0-9+().\s-]+$/u', $term) === 1) {
                        $search->orWhereRaw("REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(phone, ' ', ''), '+', ''), '-', ''), '(', ''), ')', '') LIKE ?", ['%'.$digits.'%']);
                    }
                });
            });
    }

    protected function findDelivery(int $id): OrderDelivery
    {
        return OrderDelivery::query()->visibleTo($this->actor())
            ->when($this->courierPreview, fn (Builder $query) => $query->forCourierBoard())
            ->with(['items', 'courier', 'order.completedBy.user:id,name'])->findOrFail($id);
    }

    protected function open(string $modal, OrderDelivery $delivery): void
    {
        abort_if($this->courierPreview, 403);
        $this->resetValidation();
        $this->activeId = $delivery->id;
        $this->modal = $modal;
        $this->reason = '';
        $this->expectedCashAmount = null;
        $this->correctionVersion = null;
        $this->correctionTarget = 'not_picked_up';
    }

    public function openEdit(int $id): void
    {
        $this->staff();
        $delivery = $this->findDelivery($id);
        abort_unless($delivery->isEditable(), 422);
        $this->open('edit', $delivery);
        $this->form = Arr::only($delivery->toArray(), ['name', 'phone', 'address', 'courier_id', 'notes']);
        $this->form['route'] = $this->editRouteAtOpen = $delivery->order->is_regional ? 'postal' : 'courier';
        if ($delivery->payment === 'transfer') {
            $this->form['payment_bank'] = $delivery->payment_bank;
        }
        $this->form['delivery_date'] = $delivery->delivery_date->toDateString();
        $this->itemForms = $delivery->items->mapWithKeys(fn ($item) => [$item->id => Arr::only($item->toArray(), [
            'supplier_id', 'supplier_name', 'supplier_sku', 'warehouse', 'pickup_address',
        ])])->all();
        $this->nativeSkuForms = $this->nativeSkuHashes = [];
        $this->nativeSkuSavedItemId = null;
        foreach ($delivery->items as $item) {
            $this->nativeSkuForms[$item->id] = app(SupplierItemIdentity::class)->resolve($item)['native_sku'] ?? '';
            $this->nativeSkuHashes[$item->id] = app(SupplierItemCodes::class)->editHash($item);
        }
    }

    public function updatedItemForms(mixed $value, ?string $path = null): void
    {
        $this->staff();
        if ($path === null || ! preg_match('/\A([0-9]+)\.supplier_id\z/', $path, $matches) || $this->modal !== 'edit' || ! $this->activeId) {
            return;
        }
        $item = $this->findDelivery($this->activeId)->items->firstWhere('id', (int) $matches[1]);
        abort_unless($item && isset($this->itemForms[$item->id]), 404);
        $supplier = $value ? Supplier::find((int) $value) : null;
        $this->itemForms[$item->id]['supplier_name'] = $supplier?->name ?? '';
        $this->itemForms[$item->id]['supplier_sku'] = '';
        $this->itemForms[$item->id]['warehouse'] = '';
        $this->itemForms[$item->id]['pickup_address'] = '';
        // A staged supplier change must be saved before entering that supplier's article.
        $this->nativeSkuForms[$item->id] = '';
        $this->nativeSkuHashes[$item->id] = '';
        $this->nativeSkuSavedItemId = null;
        if ($supplier && $item->product_id) {
            $offers = ProductOffer::where('product_id', $item->product_id)->where('supplier_id', $supplier->id)->get(['external_id']);
            if ($offers->count() === 1) {
                $this->itemForms[$item->id]['supplier_sku'] = (string) $offers->first()->external_id;
            }
        }
    }

    public function saveNativeSku(int $itemId): void
    {
        $user = $this->staff();
        abort_unless($this->modal === 'edit' && $this->activeId, 422);
        $item = $this->findDelivery($this->activeId)->items->firstWhere('id', $itemId);
        abort_unless($item && isset($this->nativeSkuHashes[$itemId]) && $this->nativeSkuHashes[$itemId] !== ''
            && (int) ($this->itemForms[$itemId]['supplier_id'] ?? 0) === (int) $item->supplier_id, 422);
        $this->validate(['nativeSkuForms.'.$itemId => ['nullable', 'string', 'max:191']]);
        app(SupplierItemCodes::class)->save($itemId, $this->nativeSkuForms[$itemId] ?? null, $this->nativeSkuHashes[$itemId], $user);
        $this->nativeSkuHashes[$itemId] = app(SupplierItemCodes::class)->editHash($item);
        $this->nativeSkuSavedItemId = $itemId;
    }

    public function saveEdit(): void
    {
        $user = $this->staff();
        abort_unless($this->modal === 'edit' && $this->activeId, 422);
        $delivery = $this->findDelivery($this->activeId);
        $this->validate([
            'form.name' => 'required|string|min:2|max:255',
            'form.phone' => 'required|string|min:9|max:32',
            'form.address' => [filled($delivery->address) ? 'required' : 'nullable', 'string', 'min:5', 'max:255'],
            'form.delivery_date' => 'required|date_format:Y-m-d',
            'form.courier_id' => 'nullable|integer|exists:users,id',
            'form.route' => 'required|in:courier,postal',
            'form.notes' => 'nullable|string|max:2000',
            'form.payment_bank' => 'nullable|string|max:120',
            'itemForms' => 'required|array|max:100',
            'itemForms.*' => 'required|array',
            'itemForms.*.supplier_id' => 'nullable|integer|exists:suppliers,id',
            'itemForms.*.supplier_name' => 'nullable|string|max:191',
            'itemForms.*.supplier_sku' => 'nullable|string|max:191',
            'itemForms.*.warehouse' => 'nullable|string|max:255',
            'itemForms.*.pickup_address' => 'nullable|string|max:500',
        ], ['form.route.required' => __('order_delivery_route.required')]);
        $attributes = Arr::only($this->form, ['name', 'phone', 'address', 'delivery_date', 'courier_id', 'notes', 'payment_bank']);
        $attributes['courier_id'] = ($attributes['courier_id'] ?? null) ?: null;
        if (blank($attributes['address'] ?? null)) {
            unset($attributes['address']);
        }
        if ($this->form['route'] !== $this->editRouteAtOpen) {
            $attributes['is_regional'] = $this->form['route'] === 'postal';
        }
        $items = array_map(function ($values) {
            $values = Arr::only($values, ['supplier_id', 'supplier_name', 'supplier_sku', 'warehouse', 'pickup_address']);
            $values['supplier_id'] = ($values['supplier_id'] ?? null) ?: null;

            return $values;
        }, $this->itemForms);
        $delivery = $this->manager()->updateDelivery($this->activeId, $attributes, $items, $user);
        if (! $this->allDates) {
            $this->date = $delivery->delivery_date->toDateString();
        }
        $this->saved();
    }

    public function openPostpone(int $id): void
    {
        $this->staff();
        $delivery = $this->findDelivery($id);
        abort_unless($delivery->isEditable(), 422);
        $this->open('postpone', $delivery);
        $date = CarbonImmutable::parse($delivery->delivery_date)->addDay();
        while (! in_array($date->dayOfWeek, $this->manager()->weekdays(), true)) {
            $date = $date->addDay();
        }
        $this->newDate = $date->toDateString();
    }

    public function openComment(int $id): void
    {
        $this->staff();
        $this->open('comment', $this->findDelivery($id));
    }

    public function openCancel(int $id): void
    {
        $this->staff();
        $delivery = $this->findDelivery($id);
        abort_unless($delivery->isEditable(), 422);
        $this->open('cancel', $delivery);
    }

    public function openSuspend(int $id): void
    {
        $this->staff();
        $delivery = $this->findDelivery($id);
        abort_unless($delivery->canSuspend(), 422);
        $this->open('suspend', $delivery);
    }

    public function openResume(int $id): void
    {
        $this->staff();
        $delivery = $this->findDelivery($id);
        abort_unless($delivery->canResume(), 422);
        $this->open('resume', $delivery);
        $current = $delivery->delivery_date->toDateString();
        $this->newDate = $current < CarbonImmutable::today('Asia/Tbilisi')->toDateString()
            ? $this->manager()->nextDate() : $current;
    }

    public function restoreOrder(int $id): void
    {
        $user = $this->staff();
        $delivery = $this->findDelivery($id);
        app(OrderRestorer::class)->restore($delivery->order_id, $user);

        if ($this->status === 'cancelled') {
            $this->status = 'all';
        }
        $this->closeModal();
        $this->reset('historyLimit');
        $this->dispatch('toast', message: __('order_restore.restored'));
    }

    public function openHistory(int $id): void
    {
        $this->actor();
        abort_if($this->courierPreview, 403);
        $this->open('history', $this->findDelivery($id));
    }

    public function openPickedUp(int $id): void
    {
        $this->actor();
        abort_if($this->courierPreview, 403);
        $delivery = $this->findDelivery($id);
        abort_unless(! $delivery->isHeld() && $delivery->canPickUp(), 422);
        $this->open('picked-up', $delivery);
    }

    public function openCorrection(int $id): void
    {
        abort_unless($this->actor()->isAdmin() && ! $this->courierPreview, 403);
        $delivery = $this->findDelivery($id);
        abort_unless($delivery->canCorrectActions() && $delivery->order->status !== Order::CANCELLED, 422);
        $this->open('correction', $delivery);
        $this->correctionVersion = $this->manager()->actionCorrectionVersion($delivery);
        $this->correctionTarget = $delivery->status === OrderDelivery::DELIVERED && $delivery->isPickedUp()
            ? 'picked_up' : 'not_picked_up';
    }

    public function saveCorrection(): void
    {
        $user = $this->actor();
        abort_unless($user->isAdmin() && ! $this->courierPreview, 403);
        abort_unless($this->modal === 'correction' && $this->activeId && $this->correctionVersion !== null, 422);
        $this->findDelivery($this->activeId);
        $this->validate([
            'correctionTarget' => 'required|in:not_picked_up,picked_up',
            'reason' => 'required|string|min:2|max:2000',
        ]);
        $this->manager()->correctActions($this->activeId, $this->correctionTarget, $this->reason, $user, $this->correctionVersion);
        $this->status = 'all';
        $this->saved();
    }

    public function openCashReceipt(int $id): void
    {
        $user = $this->actor();
        abort_if($this->courierPreview, 403);
        $delivery = $this->findDelivery($id);
        abort_unless($delivery->status === OrderDelivery::DELIVERED && $delivery->requiresCashReceipt(), 422);
        $amount = $this->manager()->cashAmountCents($id, $user);
        $this->open('cash-received', $delivery);
        $this->expectedCashAmount = $amount;
    }

    public function openDelivered(int $id): void
    {
        $user = $this->actor();
        abort_if($this->courierPreview, 403);
        $delivery = $this->findDelivery($id);
        abort_unless(! $delivery->isHeld() && $delivery->canDeliver() && $delivery->isPickedUp(), 422);
        if ($delivery->requiresCashReceipt()) {
            $amount = $this->manager()->cashAmountCents($id, $user);
            $this->open('cash-delivered', $delivery);
            $this->expectedCashAmount = $amount;
        } else {
            $this->open('delivered', $delivery);
        }
    }

    public function saveAction(): void
    {
        $user = $this->actor();
        abort_if($this->courierPreview, 403);
        abort_unless($this->activeId && in_array($this->modal, ['postpone', 'comment', 'cancel', 'suspend', 'resume', 'picked-up', 'delivered', 'cash-delivered', 'cash-received'], true), 422);
        $delivery = $this->findDelivery($this->activeId);
        // A staff member may have suspended this order after the courier opened the confirmation.
        if ($delivery->isHeld() && in_array($this->modal, self::DELIVERY_ACTION_MODALS, true)) {
            $this->closeModal();
            $this->dispatch('toast', message: __('delivery_suspension.courier_card_help'));
            return;
        }
        abort_if($this->modal === 'cash-received' && $delivery->status !== OrderDelivery::DELIVERED, 422);
        if (in_array($this->modal, ['delivered', 'cash-delivered'], true) && ! $delivery->isPickedUp()) {
            throw ValidationException::withMessages(['delivery' => __('delivery.errors.pickup_required')]);
        }
        if ($this->modal === 'picked-up') {
            $this->manager()->markPickedUp($this->activeId, $user);
        } elseif (in_array($this->modal, ['cash-delivered', 'cash-received'], true)) {
            abort_unless($this->expectedCashAmount !== null, 422);
            $this->manager()->markCashDelivered($this->activeId, $user, $this->expectedCashAmount);
        } elseif ($this->modal === 'delivered') {
            $this->manager()->markDelivered($this->activeId, $user);
        } else {
            $this->staff();
            if ($this->modal === 'suspend') {
                $this->reason = trim($this->reason);
                $this->validate(['reason' => 'required|string|max:2000'], [], ['reason' => __('delivery_suspension.reason')]);
                $this->manager()->suspend($this->activeId, $this->reason, $user);
                $this->status = 'held';
                $this->reset('historyLimit');
                $this->saved(__('delivery_suspension.suspended_message'));
                return;
            } elseif ($this->modal === 'resume') {
                $this->validate(['newDate' => 'required|date_format:Y-m-d'], [], ['newDate' => __('delivery_suspension.resume_date')]);
                $delivery = $this->manager()->resume($this->activeId, $user, $this->newDate);
                if (! $this->allDates) {
                    $this->date = $delivery->delivery_date->toDateString();
                }
                $this->status = $delivery->isHeld() ? 'held' : 'active';
                $this->reset('historyLimit');
                $this->saved(__($delivery->isHeld() ? 'delivery_suspension.resumed_still_held' : 'delivery_suspension.resumed_message'));
                return;
            } elseif ($this->modal === 'postpone') {
                $this->validate(['reason' => 'required|string|min:2|max:2000']);
                $this->validate(['newDate' => 'required|date_format:Y-m-d']);
                $delivery = $this->manager()->postpone($this->activeId, $this->newDate, $this->reason, $user);
                $this->date = $delivery->delivery_date->toDateString();
                $this->allDates = false;
                $this->status = 'active';
            } elseif ($this->modal === 'cancel') {
                $this->validate(['reason' => 'required|string|min:2|max:2000']);
                $this->manager()->cancel($this->activeId, $this->reason, $user);
                $this->status = 'all';
            } else {
                $this->validate(['reason' => 'required|string|min:2|max:2000']);
                $this->manager()->addComment($this->activeId, $this->reason, $user);
            }
        }
        $this->saved();
    }

    public function openSchedule(): void
    {
        abort_unless($this->actor()->isAdmin() && ! $this->courierPreview, 403);
        $this->resetValidation();
        $this->modal = 'schedule';
        $this->activeId = null;
        $this->expectedCashAmount = null;
        $this->workingDays = $this->manager()->weekdays();
    }

    public function saveSchedule(): void
    {
        $user = $this->actor();
        abort_unless($user->isAdmin() && ! $this->courierPreview && $this->modal === 'schedule', 403);
        $this->validate(['workingDays' => 'required|array|min:1|max:7', 'workingDays.*' => 'required|integer|between:0,6|distinct']);
        $this->manager()->saveWeekdays(array_map('intval', $this->workingDays), $user);
        $this->saved();
    }

    public function closeModal(): void
    {
        $this->actor();
        $this->modal = '';
        $this->activeId = null;
        $this->expectedCashAmount = null;
        $this->correctionVersion = null;
        $this->editRouteAtOpen = null;
        $this->resetValidation();
        $this->reset(['form', 'itemForms', 'nativeSkuForms', 'nativeSkuHashes', 'nativeSkuSavedItemId', 'reason', 'newDate', 'correctionTarget']);
    }

    protected function saved(?string $message = null): void
    {
        $this->closeModal();
        $this->dispatch('toast', message: $message ?? __('delivery.saved'));
    }

    public function render()
    {
        $user = $this->actor();
        $isStaff = $user->isStaff() && ! $this->courierPreview;
        $isOwner = $user->isAdmin() && ! $this->courierPreview;
        if (! in_array($this->status, ['active', 'held', 'delivered', 'cancelled', 'all'], true)) {
            $this->status = 'all';
        }
        if (! $this->validDate($this->date)) {
            $this->date = $this->manager()->nextDate();
        }
        $operators = $isStaff
            ? User::query()->where(fn (Builder $query) => $query
                ->withRole(User::OPERATOR)->orWhere(fn (Builder $admins) => $admins->withRole(User::ADMIN)))
                ->orderBy('name')->orderBy('id')->pluck('name', 'id')
            : collect();
        if ($this->operator !== '' && ! $operators->has($this->operator)) {
            $this->operator = '';
        }
        $base = $this->baseQuery();
        $counts = (clone $base)->select('status')->selectRaw('COUNT(*) AS total')->groupBy('status')->pluck('total', 'status');
        $heldCount = (clone $base)->held()->count();
        $counts['active'] = max(0, (int) ($counts['active'] ?? 0) - $heldCount);
        $counts['held'] = $heldCount;
        $regionalCount = $isStaff ? $this->baseQuery(byRegion: false)->whereHas('order', fn ($order) => $order->where('is_regional', true))->count() : 0;
        $query = (clone $base)
            ->when($this->status === 'held', fn (Builder $query) => $query->held())
            ->when($this->status === 'active', fn (Builder $query) => $query->where('status', OrderDelivery::ACTIVE)
                ->whereNotIn('id', OrderDelivery::query()->held()->select('id')))
            ->when(in_array($this->status, ['delivered', 'cancelled'], true), fn (Builder $query) => $query->where('status', $this->status));
        $cashTotals = $isOwner && $this->cashOnly ? app(CourierCashReport::class)->totals($query, $user) : null;
        $deliveries = $query
            ->with([
                'items', 'courier:id,name', 'order.completedBy.user:id,name',
                'order.events' => fn ($events) => $events->where('type', 'delivery_comment')
                    ->with('user:id,name')->latest('id')->limit(2),
            ])
            ->orderBy(OrderDeliveryItem::select('supplier_name')->whereColumn('order_delivery_id', 'order_deliveries.id')->where('is_active', true)->orderBy('supplier_name')->limit(1))
            ->orderBy('delivery_date')
            ->orderBy('id')
            ->when($this->allDates, fn (Builder $query) => $query->limit($this->historyLimit))
            ->get();
        $matchingCount = (int) ($this->status === 'all' ? $counts->sum() : ($counts[$this->status] ?? 0));
        $groups = [];
        foreach ($deliveries as $delivery) {
            $items = $delivery->items->sortBy(fn ($item) => mb_strtolower($item->supplier_name.'|'.$item->warehouse));
            $supplierNames = $items->map(fn ($item) => trim((string) $item->supplier_name))->unique();
            $supplier = $supplierNames->first() ?? '';

            // A supplier group should never split the delivery itself across cards.
            $group = match (true) {
                $supplierNames->count() > 1 => __('delivery.multi_supplier'),
                $supplier === '' => __('delivery.unassigned_supplier'),
                default => $supplier,
            };
            $groups[$group][] = ['delivery' => $delivery, 'items' => $items];
        }
        uksort($groups, fn ($a, $b) => strnatcasecmp($a, $b));
        $ordinal = 1;
        foreach ($groups as $group => $entries) {
            foreach (array_keys($entries) as $index) {
                $groups[$group][$index]['ordinal'] = $ordinal++;
            }
        }
        $selected = null;
        if ($this->activeId) {
            try {
                $selected = $this->findDelivery($this->activeId);
                // Polling can discover a new hold while the confirmation modal is open.
                if ($selected->isHeld() && in_array($this->modal, self::DELIVERY_ACTION_MODALS, true)) {
                    $this->closeModal();
                    $selected = null;
                }
            } catch (ModelNotFoundException) {
                $this->closeModal();
            }
        }
        $events = $selected && $this->modal === 'history'
            ? OrderEvent::where('order_id', $selected->order_id)->where('type', 'like', 'delivery_%')->with('user:id,name')->latest('id')->limit(100)->get()
            : collect();
        return view('livewire.admin.deliveries.index', [
            'deliveries' => $deliveries, 'groups' => $groups, 'counts' => $counts, 'regionalCount' => $regionalCount,
            'matchingCount' => $matchingCount,
            'cashTotals' => $cashTotals,
            'hasMoreHistory' => $this->allDates && $deliveries->count() < $matchingCount,
            'selectedDelivery' => $selected, 'events' => $events,
            'isStaff' => $isStaff, 'isOwner' => $isOwner,
            'pickupFilter' => $this->pickupFilter, 'routeFilter' => $this->routeFilter,
            'isPreview' => $this->courierPreview,
            'weekdays' => $this->manager()->weekdays(),
            'suppliers' => $isStaff ? Supplier::orderBy('name')->get(['id', 'name']) : collect(),
            'couriers' => $isStaff ? User::withRole(User::COURIER)->orderBy('name')->get(['id', 'name']) : collect(),
            'operators' => $operators,
            'methods' => PaymentMethod::withTranslation()->get()->keyBy('code'),
        ])->layout($isStaff ? 'layouts.admin' : 'layouts.courier', [
            'title' => __('delivery.title'), 'courierPreview' => $this->courierPreview,
        ]);
    }
}
