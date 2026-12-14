<?php

namespace App\Livewire\Admin\Orders;

use App\Models\Order;
use App\Models\OrderDelivery;
use App\Models\OrderEvent;
use App\Models\PaymentMethod;
use App\Models\PaymentTransaction;
use App\Models\User;
use App\Services\Delivery\OrderDeliveryManager;
use App\Services\Orders\CashApproval;
use App\Services\Orders\OrderDeliveryRoute;
use App\Services\Payments\InstallmentBankReply;
use App\Services\Payments\PaymentCheck;
use App\Services\SalesChat\LeadWorkflow;
use App\Services\SalesChat\SalesChatSettings;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

class Index extends Component
{
    use WithPagination;

    public const FLOW = [Order::VIEWED, Order::COMPLETED];

    /*
     | An order nobody has to touch again: sold and paid for. It stays in the
     | shop's records on a chip of its own, as the cancelled ones are on
     | theirs. A completed order still unpaid stays out of the paid group.
     */
    public const DONE = 'done';

    public const HELD = 'held';

    /* Cash to the courier above the limit, waiting for the owner. */
    public const APPROVAL = 'approval';

    public const ARCHIVED = Order::ARCHIVED;

    private const CHAT_LEAD_STATUSES = ['new', 'viewed', 'noanswer', 'calllater'];
    #[Url(as: 'q', except: '')]
    public string $search = '';

    #[Url(as: 'status', except: '')]
    public string $status = '';

    #[Url(as: 'pay', except: '')]
    public string $payment = '';

    #[Url(as: 'from', except: '')]
    public string $from = '';

    #[Url(as: 'to', except: '')]
    public string $to = '';

    #[Url(as: 'paid', except: '')]
    public string $paid = '';

    #[Url(as: 'sort', except: 'new')]
    public string $sort = 'new';

    #[Url(as: 'per', except: 25)]
    public int $perPage = 25;

    public array $selected = [];

    /** Bank-stage matches are shared by pagination and totals for this request. */
    protected array $bankStageMatches = [];

    public function updated($property): void
    {
        if (in_array($property, ['search', 'status', 'payment', 'paid', 'from', 'to', 'sort', 'perPage'], true)) {
            $this->resetPage();
            $this->resetPage('chatLeadsPage');
            $this->selected = [];
        }
    }

    protected function query()
    {
        return Order::query()
            ->with([
                'items', 'latestQueueAction.user:id,name', 'pickedUp.user:id,name',
                'currentFollowupOpening.user:id,name', 'currentNewOpening.user:id,name', 'followupReminder', 'followupSchedule',
            ])
            ->when(trim($this->search) !== '', function ($q) {
                /* "#IAPI-…" is how the list writes a number, so it is how one
                   gets copied back in. */
                $term = ltrim(trim($this->search), '#');
                $digits = (string) preg_replace('/\D/', '', $term);

                /* The same telephone is kept as +995599… and as 599…; the
                   country code typed in front would miss the second. */
                if (strlen($digits) >= 12 && str_starts_with($digits, '995')) {
                    $digits = substr($digits, 3);
                }

                $q->where(fn ($w) => $w
                    ->where('number', 'like', "%{$term}%")
                    ->orWhere('name', 'like', "%{$term}%")
                    ->orWhere('email', 'like', "%{$term}%")
                    /* Only a search with a telephone's worth of figures in it
                       looks at telephones. A name has none, and an empty
                       pattern matched every order there is. */
                    ->when(strlen($digits) >= 3, fn ($p) => $p->orWhereRaw(
                        "replace(replace(phone, ' ', ''), '-', '') like ?",
                        ['%'.$digits.'%'],
                    )));
            })
            ->when($this->status === self::DONE, fn ($q) => $this->doneOrders($q))
            ->when($this->status === self::HELD, fn ($q) => $this->heldOrders($q))
            ->when($this->status === self::APPROVAL, fn ($q) => app(CashApproval::class)->waiting($q))
            ->when($this->status === Order::NEW, fn (Builder $query) => $query
                ->where('orders.status', Order::NEW)->whereDoesntHave('currentNewOpening'))
            ->when($this->status === Order::VIEWED, fn (Builder $query) => $query
                ->where(fn (Builder $working) => $working->where('orders.status', Order::VIEWED)
                    ->orWhere(fn (Builder $opened) => $opened->where('orders.status', Order::NEW)->whereHas('currentNewOpening'))))
            ->when(
                $this->status !== '' && ! in_array($this->status, [self::DONE, self::HELD, self::APPROVAL, Order::NEW, Order::VIEWED], true),
                fn ($q) => $q->where('status', $this->status),
            )
            ->when($this->payment, fn ($q) => $q->where('payment', $this->payment))
            ->when($this->paid === 'yes', fn ($q) => $q->where('is_paid', true))
            ->when($this->paid === 'no', fn ($q) => $q->where('is_paid', false))
            ->when($this->from, fn ($q) => $q->whereDate('created_at', '>=', $this->from))
            ->when($this->to, fn ($q) => $q->whereDate('created_at', '<=', $this->to))
            ->when(str_starts_with($this->paid, 'bank:'), fn ($q) => $this->bankStage($q))
            ->when($this->sort === 'old', fn ($q) => $q->oldest('id'))
            ->when($this->sort === 'total-desc', fn ($q) => $q->orderByDesc('total'))
            ->when($this->sort === 'total-asc', fn ($q) => $q->orderBy('total'))
            ->when($this->sort === 'new', function ($q) {
                if ($this->status === '' || in_array($this->status, [Order::NEW, Order::VIEWED], true)) {
                    // Requeued leads belong among the newest orders, without changing their original date.
                    $lastNew = OrderEvent::query()->selectRaw('MAX(created_at)')
                        ->whereColumn('order_events.order_id', 'orders.id')
                        ->where('type', 'status')
                        ->where('to', Order::NEW);
                    $q->orderByRaw(
                        'CASE WHEN orders.status = ? THEN COALESCE(('.$lastNew->toSql().'), orders.created_at) ELSE orders.created_at END DESC',
                        [Order::NEW, ...$lastNew->getBindings()],
                    );
                }

                return $q->latest('id');
            });
    }

    protected function bankStage(Builder $query): Builder
    {
        $key = json_encode([$this->paid, $this->search, $this->status, $this->payment, $this->from, $this->to]);
        if (! array_key_exists($key, $this->bankStageMatches)) {
            $this->bankStageMatches[$key] = app(InstallmentBankReply::class)
                ->matchingOrderIds($query, substr($this->paid, 5));
        }

        return $query->whereIntegerInRaw('orders.id', $this->bankStageMatches[$key]);
    }

    /* A paid, completed order on a delivery hold still needs attention.
       The same predicate drives both the chip count and its filtered list. */
    protected function doneOrders($query)
    {
        return $query->where('status', Order::COMPLETED)
            ->where('is_paid', true)
            ->whereNotIn('orders.id', OrderDelivery::query()->held()->select('order_id'));
    }

    protected function heldOrders($query)
    {
        return $query->whereIn('orders.id', OrderDelivery::query()->held()->select('order_id'));
    }

    public function render()
    {
        $orders = $this->query()->paginate($this->perPage);
        $methods = PaymentMethod::orderBy('sort_order')->orderBy('id')->get();

        return view('livewire.admin.orders.index', [
            'orders' => $orders,
            'counts' => $this->statusCounts(),
            'statuses' => $this->statuses(),
            'totals' => $this->totals(),
            'methods' => $methods,
            'bankReplies' => app(InstallmentBankReply::class)->forOrders($orders->getCollection(), $methods),
            'bankStates' => InstallmentBankReply::SUMMARY_STATES,
            'canDelete' => Gate::allows('owner'),
            'heldIds' => OrderDelivery::query()->held()->whereIn('order_id', $orders->pluck('id'))
                ->pluck('order_id')->flip(),

            /* Which rows have an online payment still waiting on the bank. */
            'awaiting' => Order::whereKey($orders->pluck('id'))
                ->where('is_paid', false)
                ->whereHas('transactions', fn ($q) => $q->whereIn('status', [
                    PaymentTransaction::PENDING,
                    PaymentTransaction::FAILED,
                ]))
                ->pluck('id')
                ->flip(),
            'done' => $this->doneOrders(Order::query())->count(),
            'approvalCount' => app(CashApproval::class)->waiting(Order::query())->count(),
            'approvalIds' => app(CashApproval::class)->waiting(Order::whereKey($orders->pluck('id')))->pluck('id')->flip(),
            'allCount' => Order::query()->count(),
            ...$this->chatLeadProjection(),
        ])->layout('layouts.admin', ['title' => __('admin.orders')]);
    }

    /** A chat callback is an inquiry, not an Order. Never include it in order/payment totals or bulk selection. */
    protected function chatLeadProjection(): array
    {
        $empty = ['chatLeadCounts' => [], 'chatLeads' => null, 'chatLeadsAvailable' => false];
        $actor = auth()->user();
        if (! ($actor instanceof User) || ! Gate::allows('admin') || ! class_exists(LeadWorkflow::class) || ! class_exists(SalesChatSettings::class)
            || ! Route::has('admin.sales-chat.leads') || ! app(SalesChatSettings::class)->enabled()) {
            return $empty;
        }

        $workflow = app(LeadWorkflow::class);
        if (! $workflow->canAccess($actor)) {
            return $empty;
        }

        // Count the independently authorized inquiry population, just as the
        // existing order chips count actual orders independently of search.
        $allLeads = $workflow->commonQueue($actor)->reorder();
        $counts = DB::query()->fromSub($allLeads->toBase(), 'chat_queue')
            ->selectRaw('workflow_queue_status, count(*) as n')->groupBy('workflow_queue_status')
            ->pluck('n', 'workflow_queue_status')->map(fn ($value) => (int) $value)->all();

        // A lead has no order total or bank/payment settlement. Do not imply it
        // matches any actual-order payment filter or monetary sorting mode.
        $rows = null;
        if ($this->payment === '' && $this->paid === '' && in_array($this->sort, ['new', 'old'], true)
            && ($this->status === '' || in_array($this->status, self::CHAT_LEAD_STATUSES, true))) {
            $rows = $workflow->commonQueue($actor, $this->status === '' ? null : $this->status)
                ->when(trim($this->search) !== '', function (Builder $query): void {
                    $term = mb_substr(ltrim(trim($this->search), '#'), 0, 100);
                    $telephone = preg_match('/^[0-9+().\s-]+$/u', $term) === 1;
                    $digits = (string) preg_replace('/\D/', '', $term);
                    if (strlen($digits) >= 12 && str_starts_with($digits, '995')) {
                        $digits = substr($digits, 3);
                    }
                    $query->where(function (Builder $search) use ($term, $telephone, $digits): void {
                        $search->where('callback_requests.name', 'like', '%'.$term.'%')
                            ->orWhere('callback_requests.product_name', 'like', '%'.$term.'%')
                            ->orWhere('callback_requests.product_sku', 'like', '%'.$term.'%');
                        if ($telephone && strlen($digits) >= 3) {
                            $search->orWhereRaw("replace(replace(replace(replace(replace(callback_requests.phone, ' ', ''), '-', ''), '+', ''), '(', ''), ')', '') like ?", ['%'.$digits.'%']);
                        }
                        if (preg_match('/^(?:lead[- ]?)?([1-9][0-9]*)$/iD', $term, $matches) === 1) {
                            $search->orWhere('callback_requests.id', $matches[1]);
                        }
                    });
                })
                ->when($this->from !== '', fn (Builder $query) => $query->whereDate('callback_requests.created_at', '>=', $this->from))
                ->when($this->to !== '', fn (Builder $query) => $query->whereDate('callback_requests.created_at', '<=', $this->to))
                ->reorder()
                ->when($this->sort === 'old', fn (Builder $query) => $query->oldest('callback_requests.created_at')->oldest('callback_requests.id'),
                    fn (Builder $query) => $query->orderByDesc('workflow_queue_at')->orderByDesc('callback_requests.id'))
                ->paginate(in_array($this->perPage, [25, 50, 100], true) ? $this->perPage : 25, ['*'], 'chatLeadsPage');
        }

        return ['chatLeadCounts' => $counts, 'chatLeads' => $rows, 'chatLeadsAvailable' => true];
    }

    public function statuses(): array
    {
        return [...Order::labels(), self::HELD => __('delivery.held')];
    }

    protected function statusCounts(): array
    {
        $counts = Order::selectRaw('status, count(*) as n')
            ->groupBy('status')
            ->pluck('n', 'status')
            ->all();

        $openedNew = Order::where('status', Order::NEW)->whereHas('currentNewOpening')->count();
        $counts[Order::NEW] = max(0, (int) ($counts[Order::NEW] ?? 0) - $openedNew);
        $counts[Order::VIEWED] = (int) ($counts[Order::VIEWED] ?? 0) + $openedNew;
        $counts[self::HELD] = $this->heldOrders(Order::query())->count();

        return $counts;
    }

    protected function totals(): array
    {
        $row = $this->query()->reorder()
            ->selectRaw('count(*) as orders, coalesce(sum(total), 0) as revenue')
            ->first();

        return [
            'orders' => (int) ($row->orders ?? 0),
            'revenue' => (float) ($row->revenue ?? 0),
        ];
    }

    public function resetFilters(): void
    {
        $this->reset(['search', 'status', 'payment', 'paid', 'from', 'to']);
        $this->resetPage();
        $this->resetPage('chatLeadsPage');
    }

    public function hasFilters(): bool
    {
        return $this->search !== '' || $this->status || $this->payment || $this->paid || $this->from || $this->to;
    }

    public function deleteOrder(int $id): void
    {
        if (! Gate::allows('owner')) {
            $this->dispatch('toast', message: __('admin.order_delete_denied'), type: 'error');

            return;
        }

        $order = Order::find($id);

        if (! $order) {
            return;
        }

        $number = $order->number;

        $order->events()->create([
            'user_id' => auth()->id(),
            'type' => 'status',
            'from' => $order->status,
            'to' => 'deleted',
        ]);

        $order->delete();

        $this->selected = array_values(array_diff($this->selected, [$id]));

        $this->dispatch('toast', message: __('admin.order_deleted', ['number' => $number]));
    }

    /* The same question the order page asks, from the row — so a shelf full
       of orders can be settled without opening each one. */
    public function recheckPayment(int $id): void
    {
        $order = Order::find($id);

        if (! $order || $order->is_paid) {
            return;
        }

        $answer = app(PaymentCheck::class)->ask($order);

        $this->dispatch('toast', message: '#'.$order->number.' — '.$answer['message'], type: $answer['type']);
    }

    public function advance(int $id): void
    {
        Gate::authorize('admin');
        $order = Order::findOrFail($id);
        $position = array_search($order->status, self::FLOW, true);

        if ($position === false || $position === count(self::FLOW) - 1) {
            return;
        }

        $this->setStatus($order, self::FLOW[$position + 1]);
    }

    public function bulkAdvance(): void
    {
        Gate::authorize('admin');
        $count = DB::transaction(function () {
            $orders = Order::whereKey($this->selected)->lockForUpdate()->get();
            foreach ($orders as $order) {
                $position = array_search($order->status, self::FLOW, true);
                if ($position !== false && $position < count(self::FLOW) - 1) {
                    $this->assertCompletion($order, self::FLOW[$position + 1]);
                }
            }
            $changed = 0;
            foreach ($orders as $order) {
                $position = array_search($order->status, self::FLOW, true);
                if ($position !== false && $position < count(self::FLOW) - 1) {
                    $changed += (int) $this->setStatus($order, self::FLOW[$position + 1], silent: true);
                }
            }

            return $changed;
        });
        $this->selected = [];

        $this->dispatch('toast', message: __('admin.orders_advanced', ['count' => $count]));
    }

    protected function assertCompletion(Order $order, string $status): void
    {
        if ($status !== Order::COMPLETED) {
            return;
        }
        if ($order->payment === 'transfer') {
            if (trim((string) $order->payment_bank) === '') {
                throw ValidationException::withMessages(['paymentBank' => __('delivery.transfer_bank_required_order', ['number' => $order->number])]);
            }
            if (! $order->is_paid) {
                throw ValidationException::withMessages(['transferPayment' => __('delivery.transfer_payment_required_order', ['number' => $order->number])]);
            }
        }
        app(CashApproval::class)->guard($order, $status, auth()->user());
        OrderDeliveryRoute::requireForCompletion($order, includeNumber: true);
    }

    protected function setStatus(Order $order, string $status, bool $silent = false): bool
    {
        Gate::authorize('admin');
        $changed = DB::transaction(function () use ($order, $status) {
            $current = Order::whereKey($order->id)->lockForUpdate()->firstOrFail();
            if ($current->status === $status) {
                return false;
            }
            $this->assertCompletion($current, $status);
            $from = $current->status;
            $current->update(['status' => $status]);

            $current->events()->create([
                'user_id' => auth()->id(),
                'type' => 'status',
                'from' => $from,
                'to' => $status,
            ]);
            if ($status === Order::COMPLETED) {
                $deliveries = app(OrderDeliveryManager::class);
                if ($deliveries->eligible($current)) {
                    $deliveries->sync($current, operatorApproved: true);
                }
            }

            return true;
        });

        if ($changed && ! $silent) {
            $this->dispatch('toast', message: __('admin.order_status_changed', [
                'number' => $order->number,
                'status' => $this->statuses()[$status] ?? $status,
            ]));
        }

        return $changed;
    }
}
