<?php

namespace App\Livewire\Admin\Orders;

use App\Livewire\Admin\Orders\Concerns\EditsOrder;
use App\Models\DeliveryCity;
use App\Models\Order;
use App\Models\OrderDelivery;
use App\Models\PaymentMethod;
use App\Models\PaymentTransaction;
use App\Models\QuickPaymentStart;
use App\Models\User;
use App\Services\Delivery\OrderDeliveryManager;
use App\Services\Facebook\Pixel;
use App\Services\OrderFollowup;
use App\Services\Orders\CashApproval;
use App\Services\Orders\OrderDeliveryRoute;
use App\Services\Orders\OrderRestorer;
use App\Services\Orders\OrderResponsibility;
use App\Services\Payments\InstallmentBankReply;
use App\Services\Payments\PaymentCheck;
use App\Services\Payments\PaymentManager;
use App\Services\Sender\SmsOffice;
use App\Support\Figure;
use App\Support\Phone;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\URL;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Component;

class Show extends Component
{
    use EditsOrder;

    public const COMPLETED = 'completed';

    public Order $order;

    public string $status = '';

    public string $note = '';

    public string $followupDate = '';

    public string $followupTime = '';

    public ?int $responsibleAgentId = null;

    #[Locked]
    public string $responsibilityVersion = '';

    #[Locked]
    public bool $mustRecordOutcome = false;

    #[Locked]
    public string $statusAtOpen = '';

    public function mount(Order $order): void
    {
        $order = $this->markSeen($order);

        $this->order = $order->load(['items.product.images', 'events.user', 'user']);
        $this->prepareOutcome();

        /* The order is corrected where it is read, so the fields are filled
           the moment it opens -- there is no editor to ask for first. */
        $this->fillFromOrder();
        $this->loadResponsibility();
    }

    private function loadResponsibility(): void
    {
        $responsibility = app(OrderResponsibility::class)->details($this->order);
        $this->responsibleAgentId = $responsibility['id'];
        $this->responsibilityVersion = $responsibility['version'];
    }

    public function saveResponsibleOperator(): void
    {
        Gate::authorize('owner');
        $this->validate(['responsibleAgentId' => ['required', 'integer', 'min:1']], [
            'responsibleAgentId.required' => __('admin_order_edit.choose_operator'),
        ]);
        $this->order = app(OrderResponsibility::class)->assign(
            $this->order->id, $this->responsibleAgentId, auth()->user(), $this->responsibilityVersion,
        )->load(['items.product.images', 'events.user', 'user']);
        $this->loadResponsibility();
        $this->dispatch('toast', message: __('admin_order_edit.saved'));
    }

    /* Record the opener for the current cycle without changing its outcome. */
    protected function markSeen(Order $order): Order
    {
        $userId = auth()->id();

        if ($userId === null || Gate::denies('admin') || User::find($userId)?->isAdmin()) {
            return $order;
        }

        return app(OrderFollowup::class)->markOpened($order, (int) $userId);
    }

    public function render()
    {
        $total = $this->total();
        $deliveryManager = app(OrderDeliveryManager::class);
        $deliveryInstalled = $deliveryManager->isInstalled();
        $labels = Order::labels();

        return view('livewire.admin.orders.show', [
            'statuses' => $labels,
            'outcomeStatuses' => collect($this->outcomeOptions($this->order))
                ->mapWithKeys(fn (string $outcome) => [$outcome => $labels[$outcome]])->all(),
            'queuePickup' => $this->order->queuePickup(),
            'currentFollowupAt' => $this->order->followupSchedule?->due_at,
            'events' => $this->order->events()->with('user')->latest()->get(),
            'responsibility' => app(OrderResponsibility::class)->details($this->order),
            'responsibilityOperators' => auth()->user()?->isAdmin()
                ? User::query()->where(fn ($q) => $q->withRole(User::OPERATOR)
                    ->orWhere(fn ($admins) => $admins->withRole(User::ADMIN)))
                    ->orderBy('name')->get(['id', 'name'])
                : collect(),
            'payLink' => $this->payLink(),
            'transaction' => $this->order->transactions()->latest('id')->first(),
            'bankReply' => app(InstallmentBankReply::class)->forOrders(collect([$this->order]))[$this->order->id] ?? null,
            'fulfillment' => $deliveryInstalled
                ? OrderDelivery::where('order_id', $this->order->id)->first()
                : null,
            'canSendToDelivery' => $deliveryInstalled && $deliveryManager->eligible($this->order)
                && ! $deliveryManager->hasRecordedHandover($this->order),
            'locked' => $this->lockedBy(),
            'lines' => $this->lines(),
            'subtotal' => $this->subtotal(),
            'shipping' => $this->shipping(),
            'total' => $total,
            'cities' => DeliveryCity::active()->withTranslation()->get(),
            'methods' => PaymentMethod::active()->withTranslation()->get(),
            'fits' => PaymentMethod::active()->get()
                ->mapWithKeys(fn (PaymentMethod $m) => [$m->code => $m->fitsTotal($total)])
                ->all(),
            'found' => $this->found(),
            'cash' => $this->cashApproval(),
        ])->layout('layouts.admin', [
            'title' => __('admin.order').' #'.$this->order->number,
        ]);
    }

    public function sendToDelivery(): void
    {
        Gate::authorize('admin');

        if (! $this->saveAddress()) {
            return;
        }

        $manager = app(OrderDeliveryManager::class);
        $order = $this->order->fresh('items');

        if (! $order || ! $manager->isInstalled() || ! $manager->eligible($order)) {
            $this->dispatch('toast', type: 'error', message: __('delivery.order_ineligible'));

            return;
        }

        if (! $manager->sync($order, allowHistorical: true)) {
            $this->dispatch('toast', type: 'error', message: __('delivery.order_ineligible'));

            return;
        }
        $this->redirect(route('admin.deliveries', ['q' => $order->number]), navigate: false);
    }

    public function changeStatus(): void
    {
        Gate::authorize('admin');
        $this->note = trim($this->note);
        $this->validate([
            'status' => ['required', 'in:'.implode(',', Order::LEAD_OUTCOMES)],
            'note' => [($this->status === Order::CANCELLED ? 'required' : 'nullable'), 'string', 'max:2000'],
        ], [
            'status.required' => __('order_lead.record_outcome'),
            'status.in' => __('order_lead.outcome_invalid'),
            'note.required' => __('order_lead.cancel_reason_required'),
        ]);
        $dueAt = $this->callbackDeadline();

        if ($this->statusAtOpen === Order::CANCELLED) {
            throw ValidationException::withMessages(['status' => __('order_restore.restore_first')]);
        }

        if ($this->status !== self::COMPLETED && ! $this->saveAddress()) {
            return;
        }

        $changed = DB::transaction(function () use ($dueAt) {
            $order = Order::whereKey($this->order->id)->lockForUpdate()->firstOrFail();
            if ($this->statusAtOpen !== '' && in_array($this->statusAtOpen, Order::LEAD_STATUSES, true)
                && $order->status !== $this->statusAtOpen
                && ! ($order->status === Order::NEW && $order->followupReminder?->from === $this->statusAtOpen)) {
                $this->order = $order;
                $this->status = $this->statusAtOpen = $order->status;
                $this->mustRecordOutcome = false;
                $this->addError('status', __('order_lead.outcome_changed_elsewhere'));

                return false;
            }
            if ($order->status === Order::CANCELLED) {
                throw ValidationException::withMessages(['status' => __('order_restore.restore_first')]);
            }
            if (! in_array($this->status, $this->outcomeOptions($order), true)) {
                throw ValidationException::withMessages(['status' => __('order_lead.outcome_invalid')]);
            }
            $from = $order->status;
            if ($this->status === $from && $from === self::COMPLETED) {
                return false;
            }
            $completingDelivery = $this->status === self::COMPLETED && $order->delivery === 'courier';
            $beforeBank = $order->payment_bank;
            if ($this->status === self::COMPLETED && $order->payment === 'transfer') {
                $this->paymentBank = trim($this->paymentBank);
                $this->validate(['paymentBank' => ['required', 'string', 'max:120']], [
                    'paymentBank.required' => __('delivery.transfer_bank_required'),
                ]);
                if (! $order->is_paid) {
                    throw ValidationException::withMessages(['transferPayment' => __('delivery.transfer_payment_required')]);
                }
                $order->payment_bank = $this->paymentBank;
            }
            if ($completingDelivery) {
                $this->fillCompletionDelivery($order);
            }
            $deliveryChanged = $order->isDirty(['address', 'shipping', 'comment']);
            app(CashApproval::class)->guard($order, $this->status, auth()->user());
            if ($completingDelivery) {
                OrderDeliveryRoute::confirm($order, $this->deliveryRoute, auth()->id());
            }
            $order->status = $this->status;
            $order->save();
            $this->auditPaymentBankChange($order, $beforeBank);
            if ($deliveryChanged) {
                $order->events()->create([
                    'user_id' => auth()->id(),
                    'type' => 'note',
                    'note' => __('order_delivery_route.details_updated'),
                ]);
            }
            $order->events()->create([
                'user_id' => auth()->id(),
                'type' => 'status',
                'from' => $from,
                'to' => $this->status,
                'note' => $this->note === '' ? null : $this->note,
            ]);
            if (OrderFollowup::isFollowup($order->status)) {
                app(OrderFollowup::class)->arm($order, auth()->id(), $dueAt);
            }
            if ($this->status === self::COMPLETED) {
                $deliveries = app(OrderDeliveryManager::class);
                if ($deliveries->eligible($order)) {
                    $deliveries->sync($order, operatorApproved: true);
                }
            }
            $this->order = $order;

            return true;
        });

        if (! $changed) {
            return;
        }

        if ($this->status === self::COMPLETED) {
            $this->reportSale();
        }

        $this->note = $this->followupDate = $this->followupTime = '';
        $this->mustRecordOutcome = false;
        $this->statusAtOpen = $this->order->status;
        $this->order->refresh()->load(['items.product.images', 'events.user']);

        $this->dispatch('toast', message: __('admin.saved'));
        $this->redirectRoute('admin.orders', navigate: true);
    }

    private function fillCompletionDelivery(Order $order): void
    {
        $this->shippingOverride = Figure::typed($this->shippingOverride);
        $this->validate([
            'deliveryRoute' => ['required', 'in:courier,postal'],
            'completionAddress' => ['nullable', 'string', 'max:255'],
            'shippingOverride' => ['nullable', 'numeric', 'min:0'],
            'comment' => ['nullable', 'string', 'max:1000'],
        ], [
            'deliveryRoute.required' => __('order_delivery_route.required'),
            'deliveryRoute.in' => __('order_delivery_route.required'),
        ]);

        if ($this->completionAddress !== $this->savedAddress && trim($this->completionAddress) === '') {
            throw ValidationException::withMessages(['completionAddress' => __('order_address.required')]);
        }
        $order->address = $this->addressForSave($order, 'completionAddress');

        $shipping = filled($this->shippingOverride) ? round((float) $this->shippingOverride, 2) : $this->savedShipping;
        if ($shipping !== $this->savedShipping) {
            if ((float) $order->shipping !== $this->savedShipping && (float) $order->shipping !== $shipping) {
                throw ValidationException::withMessages(['shippingOverride' => __('order_delivery_route.details_conflict')]);
            }
            $order->shipping = $shipping;
            $order->total = round((float) $order->subtotal + $shipping, 2);
        }

        if ($this->comment !== $this->savedComment) {
            if ((string) $order->comment !== $this->savedComment && (string) $order->comment !== $this->comment) {
                throw ValidationException::withMessages(['comment' => __('order_delivery_route.details_conflict')]);
            }
            $order->comment = $this->comment === '' ? null : $this->comment;
        }
    }

    private function prepareOutcome(): void
    {
        $this->statusAtOpen = $this->order->status;
        $isLead = in_array($this->statusAtOpen, Order::LEAD_STATUSES, true);
        $passiveAdmin = User::find(auth()->id())?->isAdmin() === true;
        $this->status = $passiveAdmin || ($isLead && ! OrderFollowup::isFollowup($this->statusAtOpen)) ? '' : $this->statusAtOpen;
        $this->mustRecordOutcome = ! $passiveAdmin && $isLead && Gate::allows('admin');
    }

    private function callbackDeadline(): ?CarbonImmutable
    {
        if ($this->status !== Order::CALLLATER) {
            return null;
        }
        $this->followupDate = trim($this->followupDate);
        $this->followupTime = trim($this->followupTime);
        $this->validate([
            'followupDate' => ['required', 'date_format:Y-m-d'],
            'followupTime' => ['required', 'regex:/\A(?:[01]?[0-9]|2[0-3]):?[0-5][0-9]\z/'],
        ], [
            'followupDate.required' => __('order_lead.callback_date_required'),
            'followupDate.date_format' => __('order_lead.callback_date_required'),
            'followupTime.required' => __('order_lead.callback_time_required'),
            'followupTime.regex' => __('order_lead.callback_time_format'),
        ]);
        $digits = str_pad(str_replace(':', '', $this->followupTime), 4, '0', STR_PAD_LEFT);
        $time = substr($digits, 0, 2).':'.substr($digits, 2, 2);
        $deadline = CarbonImmutable::createFromFormat('!Y-m-d H:i', $this->followupDate.' '.$time, 'Asia/Tbilisi');
        if ($deadline->lessThanOrEqualTo(now('Asia/Tbilisi'))) {
            throw ValidationException::withMessages(['followupTime' => __('order_lead.call_time_future')]);
        }

        return $deadline;
    }

    private function outcomeOptions(Order $order): array
    {
        // An operator's result can describe a new payment plan for any active lead.
        return in_array($order->status, Order::LEAD_STATUSES, true)
            ? Order::LEAD_OUTCOMES
            : array_diff(Order::LEAD_OUTCOMES, [Order::SELECTING, Order::LINK_SENT, Order::AWAITING_TRANSFER, Order::INSTALLMENT_SUBMITTED]);
    }

    /* The owner's yes to a large order paid to the courier. */
    public function approveCash(CashApproval $approval): void
    {
        Gate::authorize('owner');

        $given = DB::transaction(function () use ($approval) {
            $order = Order::whereKey($this->order->id)->lockForUpdate()->firstOrFail();
            if (! $approval->needed($order)) {
                return false;
            }
            $approval->approve($order, auth()->user());

            return true;
        });

        $this->order->refresh()->load(['items.product.images', 'events.user']);
        $this->resetErrorBag('cashApproval');

        if ($given) {
            $this->dispatch('toast', message: __('admin.cash_approval_done'));
        }
    }

    /** @return array<string, mixed>|null */
    protected function cashApproval(): ?array
    {
        $approval = app(CashApproval::class);

        if (! $approval->applies($this->order) && $this->order->cash_approved_at === null) {
            return null;
        }

        return [
            'needed' => $approval->needed($this->order),
            'limit' => $approval->limit(),
            'by' => $this->order->cash_approved_at ? $this->order->cashApprover?->name : null,
            'at' => $this->order->cash_approved_at,
            'amount' => $this->order->cash_approved_total,
        ];
    }

    public function restoreOrder(): void
    {
        Gate::authorize('admin');

        app(OrderRestorer::class)->restore($this->order->id, auth()->user());
        $this->order = $this->order->fresh(['items.product.images', 'events.user', 'user']);
        $this->prepareOutcome();
        $this->note = '';
        $this->followupDate = $this->followupTime = '';
        $this->resetValidation();
        $this->fillFromOrder();
        $this->loadResponsibility();

        $this->dispatch('toast', message: __('order_restore.restored'));
    }

    protected function reportSale(): void
    {
        if (! $this->order->is_paid || ! $this->order->paid_at || $this->order->status === Order::CANCELLED) {
            return;
        }

        $pixel = app(Pixel::class);

        try {
            /* Nothing was remembered from a browser for an order written here,
               so the event is given the customer's own details to carry. */
            $pixel->snapshotForStaffOrder($this->order);

            $sent = $pixel->reportPurchase($this->order->fresh('items'), offline: true);
        } catch (\Throwable $e) {
            report($e);

            return;
        }

        if ($sent) {
            $this->order->events()->create([
                'user_id' => auth()->id(),
                'type' => 'note',
                'note' => __('admin.purchase_reported'),
            ]);
        }
    }

    public function addNote(): void
    {
        if (trim($this->note) === '') {
            return;
        }

        $this->order->events()->create([
            'user_id' => auth()->id(),
            'type' => 'note',
            'note' => trim($this->note),
        ]);

        $this->note = '';
        $this->order->load('events.user');

        $this->dispatch('toast', message: __('admin.saved'));
    }

    /*
     | A payment the bank has not answered for yet. While one is open no other
     | can be started -- time alone never authorises a second attempt -- so an
     | order with one is stuck until somebody asks the bank how it ended.
     */
    public function lockedBy(): ?PaymentTransaction
    {
        $pending = $this->order->transactions()
            ->where('status', PaymentTransaction::PENDING)
            ->latest('id')
            ->first();

        if (! $pending || $this->order->is_paid) {
            return null;
        }

        $method = PaymentMethod::active()->where('code', $this->order->payment)->first();

        /* Paying the same way again can reuse the attempt; it is a different
           way of paying that cannot start while this one is open. */
        return $method && $method->driver === $pending->driver ? null : $pending;
    }

    public function payLink(): ?string
    {
        $method = PaymentMethod::active()->where('code', $this->order->payment)->first();

        $payable = $method
            && $method->is_online
            && $method->driver
            && app(PaymentManager::class)->has($method->driver);

        if (! $payable || $this->order->is_paid
            || $this->order->status === Order::CANCELLED) {
            return null;
        }

        /* No end date: a customer paying a week later, from the text message
           still on their phone, was turned away. The signature still keeps
           anyone from making one up, and the page itself refuses an order
           that is paid or cancelled by then. */
        return URL::signedRoute('order.pay', [
            'number' => $this->order->number,
        ]);
    }

    /* "Pay here": the fee typed on the form first, then the page that pays. */
    public function payHere(): ?string
    {
        $this->carryShipping();

        return $this->payLink();
    }

    public function sendPayLink(): void
    {
        $this->carryShipping();

        $link = $this->payLink();

        if (! $link) {
            $this->dispatch('toast', type: 'error', message: __('admin.pay_link_unavailable'));

            return;
        }

        if (Phone::dial($this->order->phone) === null) {
            $this->dispatch('toast', type: 'error', message: __('admin.pay_link_no_phone'));

            return;
        }

        /* Sent there and then, not left for a queue: the operator is on the
           phone with the customer and needs to know it went -- and with no
           worker running, a queued message never did. */
        $sent = app(SmsOffice::class)->send($this->order->phone, __('sms.pay_link', [
            'number' => $this->order->number,
            'total' => money($this->order->total),
            'link' => $link,
        ]));

        if (! $sent) {
            $this->dispatch('toast', type: 'error', message: __('admin.pay_link_sms_failed'));

            return;
        }

        $this->order->events()->create([
            'user_id' => auth()->id(),
            'type' => 'payment',
            'note' => __('admin.pay_link_sent', ['phone' => $this->order->phone]),
        ]);

        $this->order->refresh()->load(['items.product.images', 'events.user']);

        $this->dispatch('toast', message: __('admin.pay_link_sent_toast'));
    }

    /*
     | A new application at the bank, from the same link.
     |
     | Credo lets an application lapse after ten or fifteen minutes. The shop
     | still held it as waiting and would not start another while it could not
     | be sure the first was unpaid, so the customer's link led nowhere. The
     | bank is asked first: a payment that went through is never let go, and
     | one confirmed later still settles the order.
     */
    public function renewPayLink(): void
    {
        if (! $this->payLink()) {
            $this->dispatch('toast', type: 'error', message: __('admin.pay_link_unavailable'));

            return;
        }

        $answer = app(PaymentCheck::class)->ask($this->order);
        $this->order->refresh();

        if ($answer['paid'] || $this->order->is_paid) {
            $this->order->load(['items.product.images', 'events.user']);
            $this->dispatch('toast', message: $answer['message'], type: $answer['type']);

            return;
        }

        DB::transaction(function () {
            $this->order->transactions()
                ->where('status', PaymentTransaction::PENDING)
                ->update(['status' => PaymentTransaction::CANCELLED, 'checked_at' => now()]);

            /* A quick order also keeps a note of the attempt it is waiting on,
               which would stand in the way of a new one just the same. */
            QuickPaymentStart::where('order_id', $this->order->id)
                ->whereIn('status', ['starting', 'pending', 'unknown'])
                ->update(['status' => 'failed']);
        });

        $this->order->events()->create([
            'user_id' => auth()->id(),
            'type' => 'payment',
            'note' => __('admin.pay_link_renewed'),
        ]);

        $this->order->refresh()->load(['items.product.images', 'events.user']);

        $this->dispatch('toast', message: __('admin.pay_link_renewed_toast'));
    }

    /* The bank is the one that knows. The callback and the sweeper ask it on
       their own; this is the same question asked by hand, for when neither has
       come back yet and somebody is standing at the counter. */
    public function askBank(): void
    {
        $answer = app(PaymentCheck::class)->ask($this->order);

        $this->order->refresh()->load('events.user');

        $this->dispatch('toast', message: $answer['message'], type: $answer['type']);
    }

    public function markPaid(): void
    {
        Gate::authorize('admin');
        $changed = DB::transaction(function () {
            $order = Order::whereKey($this->order->id)->lockForUpdate()->firstOrFail();
            abort_if($order->payment === 'cash', 403);
            if ($order->is_paid) {
                return false;
            }
            $beforeBank = $order->payment_bank;
            if ($order->payment === 'transfer') {
                $this->paymentBank = trim($this->paymentBank);
                $this->validate(['paymentBank' => ['required', 'string', 'max:120']], [
                    'paymentBank.required' => __('delivery.transfer_bank_required'),
                ]);
                $order->payment_bank = $this->paymentBank;
            }
            $order->forceFill(['is_paid' => true, 'paid_at' => now()])->save();
            $this->auditPaymentBankChange($order, $beforeBank);
            $order->events()->create([
                'user_id' => auth()->id(),
                'type' => 'payment',
                'note' => __('admin.marked_paid'),
            ]);
            $this->order = $order;

            return true;
        });
        if (! $changed) {
            return;
        }

        $this->reportSale();

        $this->order->refresh()->load('events.user');
        $this->dispatch('toast', message: __('admin.saved'));
    }
}
