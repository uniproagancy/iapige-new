<?php

namespace App\Services\Orders;

use App\Models\Order;
use App\Models\OrderDelivery;
use App\Models\OrderEvent;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;

class OperatorSalesReport
{
    public const COMMISSION_BPS = 200;

    private const COUNT_FIELDS = [
        'orders_count', 'gross_count', 'cancelled_count', 'paid_cancelled_count',
        'net_count', 'unpaid_count', 'inactive_count',
    ];

    private const AMOUNT_FIELDS = [
        'gross_total_cents', 'gross_products_cents',
        'cancelled_total_cents', 'cancelled_products_cents',
        'all_cancelled_products_cents',
        'net_total_cents', 'net_products_cents',
    ];

    /** null selects everyone; zero selects completion events without an actor. */
    public function build(string $from, string $to, ?int $operatorId = null, string $customer = ''): array
    {
        $operators = $this->summary($from, $to);
        $customerSummary = trim($customer) === '' ? $operators : $this->summary($from, $to, $customer);
        $summary = $customerSummary->filter(fn ($row) => $operatorId === null
            || ($operatorId === 0 ? $row->operator_id === null : $row->operator_id === $operatorId))->values();

        return ['summary' => $summary, 'totals' => $this->totals($summary), 'operators' => $operators];
    }

    /** Amounts are integer cents; cancelled, unpaid and currently suspended orders never earn commission. */
    public function summary(string $from, string $to, string $customer = ''): Collection
    {
        $conditions = $this->conditions();
        $amounts = $this->amounts();
        $query = $this->baseQuery($from, $to, $customer)
            ->select('completer.name as operator_name')
            ->selectRaw(OrderResponsibility::idSql('completion').' AS operator_id')
            ->selectRaw('COUNT(*) AS orders_count');

        foreach ([
            'gross_count' => $conditions['gross_paid'],
            'cancelled_count' => $conditions['cancelled'],
            'paid_cancelled_count' => $conditions['cancelled_paid'],
            'net_count' => $conditions['net_paid'],
            'unpaid_count' => $conditions['unpaid'],
            'inactive_count' => $conditions['inactive'],
        ] as $field => $condition) {
            $query->selectRaw('SUM(CASE WHEN '.$condition.' THEN 1 ELSE 0 END) AS '.$field);
        }

        foreach ([
            'gross_total_cents' => [$conditions['gross_paid'], $amounts['total']],
            'gross_products_cents' => [$conditions['gross_paid'], $amounts['products']],
            'cancelled_total_cents' => [$conditions['cancelled_paid'], $amounts['total']],
            'cancelled_products_cents' => [$conditions['cancelled_paid'], $amounts['products']],
            'all_cancelled_products_cents' => [$conditions['cancelled'], $amounts['products']],
            'net_total_cents' => [$conditions['net_paid'], $amounts['total']],
            'net_products_cents' => [$conditions['net_paid'], $amounts['products']],
        ] as $field => [$condition, $amount]) {
            $query->selectRaw('SUM(CASE WHEN '.$condition.' THEN '.$amount.' ELSE 0 END) AS '.$field);
        }

        return $query->groupByRaw(OrderResponsibility::idSql('completion'))->groupBy('completer.name')
            ->orderBy('completer.name')->orderByRaw(OrderResponsibility::idSql('completion'))->get()
            ->map(function ($row) {
                // Use plain report rows rather than exposing partially hydrated Order models.
                $result = (object) $row->getAttributes();
                $result->operator_id = $result->operator_id === null ? null : (int) $result->operator_id;
                $result->operator_missing = $result->operator_id !== null && $result->operator_name === null;

                foreach ([...self::COUNT_FIELDS, ...self::AMOUNT_FIELDS] as $field) {
                    $result->{$field} = (int) $result->{$field};
                }

                // An unassigned sale has no operator to receive commission.
                $result->commission_cents = $result->operator_id === null ? 0 : $this->commission($result->net_products_cents);

                return $result;
            });
    }

    public function totals(Collection $summary): array
    {
        $totals = [];
        foreach ([...self::COUNT_FIELDS, ...self::AMOUNT_FIELDS, 'commission_cents'] as $field) {
            $totals[$field] = (int) $summary->sum($field);
        }

        return $totals;
    }

    public function query(string $from, string $to, ?int $operatorId = null, string $customer = ''): Builder
    {
        $conditions = $this->conditions();
        $amounts = $this->amounts();

        return $this->baseQuery($from, $to, $customer)
            ->when($operatorId !== null, fn (Builder $query) => $operatorId === 0
                ? $query->whereRaw(OrderResponsibility::idSql('completion').' IS NULL')
                : $query->whereRaw(OrderResponsibility::idSql('completion').' = ?', [$operatorId]))
            ->select('orders.*', 'completion.id as completion_event_id', 'completion.created_at as completed_at',
                'completer.name as completed_by_name')
            ->selectRaw(OrderResponsibility::idSql('completion').' AS completed_by_id')
            ->selectRaw('CASE WHEN '.$conditions['cancelled'].' THEN 1 ELSE 0 END AS is_cancelled')
            ->selectRaw('CASE WHEN '.$conditions['inactive'].' THEN 1 ELSE 0 END AS is_inactive')
            ->selectRaw('CASE WHEN '.$conditions['suspended'].' THEN 1 ELSE 0 END AS is_delivery_suspended')
            ->selectRaw($amounts['products'].' AS products_cents')
            ->selectRaw('CASE WHEN '.$conditions['commissionable'].' THEN '.$amounts['products'].' ELSE 0 END AS commissionable_products_cents')
            ->orderByDesc('completion.created_at')->orderByDesc('orders.id');
    }

    protected function baseQuery(string $from, string $to, string $customer = ''): Builder
    {
        [$start, $end] = $this->period($from, $to);
        $latest = OrderEvent::query()->select('order_id')->selectRaw('MAX(id) AS event_id')
            ->where('type', 'status')->where('to', Order::COMPLETED)->groupBy('order_id');

        // Pick the final completion first, then apply actor/date filters to that exact event.
        $query = Order::withTrashed()
            ->joinSub($latest, 'last_completion', fn ($join) => $join->on('orders.id', '=', 'last_completion.order_id'))
            ->join('order_events as completion', 'completion.id', '=', 'last_completion.event_id')
            ->leftJoin('users as completer', 'completer.id', '=', DB::raw(OrderResponsibility::idSql('completion')))
            ->where('completion.created_at', '>=', $start)->where('completion.created_at', '<', $end);

        // A status change alone is not proof that a cancelled order was ready for handover.
        $query->where(function (Builder $report) {
            $report->where(fn (Builder $active) => $active->whereNull('orders.deleted_at')->where('orders.status', '!=', Order::CANCELLED))
                ->orWhere(function (Builder $ready) {
                    $ready->where('orders.is_paid', true)
                        ->orWhere(function (Builder $paidBeforeCancellation) {
                            $paidBeforeCancellation->whereNotNull('orders.paid_at')
                                ->where(function (Builder $date) {
                                    $date->whereColumn('orders.paid_at', '<=', 'orders.deleted_at')
                                        ->orWhereExists(function ($event) {
                                            $event->selectRaw('1')->from('order_events as cancellation')
                                                ->whereColumn('cancellation.order_id', 'orders.id')
                                                ->where('cancellation.type', 'status')->where('cancellation.to', Order::CANCELLED)
                                                ->whereColumn('cancellation.id', '>', 'completion.id')
                                                ->whereColumn('cancellation.created_at', '>=', 'orders.paid_at');
                                        });
                                });
                        })
                        ->orWhereExists(function ($event) {
                            $event->selectRaw('1')->from('order_events as readiness')
                                ->whereColumn('readiness.order_id', 'orders.id')
                                ->where(fn ($history) => $history->where('readiness.type', 'delivery_created')
                                    ->orWhere(fn ($eligibility) => $eligibility->where('readiness.type', 'delivery_eligibility')->where('readiness.to', 'ready')));
                        })
                        ->orWhere(function (Builder $cash) {
                            $cash->where('orders.payment', 'cash')->where('orders.delivery', 'courier')
                                ->whereExists(fn ($method) => $method->selectRaw('1')->from('payment_methods')->where('code', 'cash')->where('is_online', false))
                                ->whereExists(fn ($item) => $item->selectRaw('1')->from('order_items')->whereColumn('order_items.order_id', 'orders.id'));
                        });
                    if (Schema::hasTable('order_deliveries')) {
                        $ready->orWhereExists(fn ($delivery) => $delivery->selectRaw('1')->from('order_deliveries')->whereColumn('order_deliveries.order_id', 'orders.id'));
                    }
                });
        });

        // Require all typed name/surname terms, even when the customer name has extra spaces or a different order.
        foreach (preg_split('/\s+/u', trim($customer), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $term) {
            $literal = strtr($term, ['!' => '!!', '%' => '!%', '_' => '!_']);
            $query->whereRaw("orders.name LIKE ? ESCAPE '!'", ['%'.$literal.'%']);
        }

        return $query;
    }

    protected function period(string $from, string $to): array
    {
        Validator::make(['from' => $from, 'to' => $to], [
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
        ])->validate();
        $storageTimezone = config('app.timezone', 'UTC');

        return [
            CarbonImmutable::parse($from, 'Asia/Tbilisi')->startOfDay()->setTimezone($storageTimezone)->format('Y-m-d H:i:s'),
            CarbonImmutable::parse($to, 'Asia/Tbilisi')->startOfDay()->addDay()->setTimezone($storageTimezone)->format('Y-m-d H:i:s'),
        ];
    }

    protected function amounts(): array
    {
        $total = 'CAST(ROUND(orders.total * 100, 0) AS SIGNED INTEGER)';
        $shipping = 'CAST(ROUND(orders.shipping * 100, 0) AS SIGNED INTEGER)';
        $difference = '('.$total.' - '.$shipping.')';

        return ['total' => $total, 'products' => '(CASE WHEN '.$difference.' > 0 THEN '.$difference.' ELSE 0 END)'];
    }

    protected function conditions(): array
    {
        // Suspension is an operational hold, not a change to order completion,
        // payment, or attribution. Only an active manual suspension temporarily
        // removes the order from recognized sales and commission; the original
        // completion event still determines the period; the audited responsible operator applies after
        // restoration. A subsequently cancelled/deleted order is still treated
        // by the existing permanent cancellation rules, even if hold history
        // is retained on its delivery record.
        // The schema guard lets the report render while an additive deployment
        // migration is still pending (and in installations without deliveries).
        $suspended = '(1 = 0)';
        if (Schema::hasTable('order_deliveries') && Schema::hasColumn('order_deliveries', 'suspended_at')) {
            $suspended = "EXISTS (SELECT 1 FROM order_deliveries AS manual_hold WHERE manual_hold.order_id = orders.id AND manual_hold.status = '".OrderDelivery::ACTIVE."' AND manual_hold.suspended_at IS NOT NULL)";
        }
        $completed = "(orders.deleted_at IS NULL AND orders.status = '".Order::COMPLETED."' AND NOT (".$suspended."))";
        $cancelled = "(orders.deleted_at IS NOT NULL OR orders.status = '".Order::CANCELLED."')";
        $inactive = "(orders.deleted_at IS NULL AND orders.status <> '".Order::CANCELLED."' AND (orders.status <> '".Order::COMPLETED."' OR ".$suspended."))";

        return [
            'gross_paid' => '(orders.is_paid = 1 AND ('.$completed.' OR '.$cancelled.'))',
            'cancelled' => $cancelled,
            'cancelled_paid' => '(orders.is_paid = 1 AND '.$cancelled.')',
            'net_paid' => '(orders.is_paid = 1 AND '.$completed.')',
            'commissionable' => '('.OrderResponsibility::idSql('completion').' IS NOT NULL AND orders.is_paid = 1 AND '.$completed.')',
            'unpaid' => '(orders.is_paid = 0 AND '.$completed.')',
            'inactive' => $inactive,
            'suspended' => "(orders.deleted_at IS NULL AND orders.status <> '".Order::CANCELLED."' AND ".$suspended.")",
        ];
    }

    protected function commission(int $cents): int
    {
        // Fixed 2%, rounded once on the operator's period total; no floating-point money.
        return intdiv($cents, 10000) * self::COMMISSION_BPS
            + intdiv(($cents % 10000) * self::COMMISSION_BPS + 5000, 10000);
    }
}
