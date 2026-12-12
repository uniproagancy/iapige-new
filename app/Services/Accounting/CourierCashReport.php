<?php

namespace App\Services\Accounting;

use App\Models\Order;
use App\Models\OrderDelivery;
use App\Models\ProcurementPostalOrder;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class CourierCashReport
{
    public const TIMEZONE = 'Asia/Tbilisi';

    public function __construct(private readonly DeliveryAccounting $accounting) {}

    public function data(string $from, string $to, User $actor, ?int $courier = null): array
    {
        abort_unless($actor->isAdmin(), 403);
        $this->accounting->validatePeriod($from, $to);
        $endExclusive = CarbonImmutable::parse($to, self::TIMEZONE)->addDay()->toDateString();

        $deliveries = DB::transaction(fn () => $this->confirmedDeliveries(OrderDelivery::query()->visibleTo($actor))
            ->where('delivery_date', '>=', $from)->where('delivery_date', '<', $endExclusive)
            ->with(['order:id,number,name', 'order.items:id,order_id,name,qty',
                'items:id,order_delivery_id,name,qty', 'cashReceivedBy:id,name'])
            ->orderBy('delivery_date')->orderBy('cash_received_at')->orderBy('id')
            ->get(['id', 'delivery_date', 'order_id', 'name', 'status', 'cash_received_at', 'cash_received_amount', 'cash_received_by', 'shipping']));

        $couriers = [];
        $rows = [];
        $totals = ['orders' => 0, 'received_cents' => 0, 'fee_cents' => 0, 'remittance_cents' => 0];
        foreach ($deliveries as $delivery) {
            $collector = $delivery->cashReceivedBy;
            if ($collector === null || $delivery->order === null) {
                continue;
            }

            $couriers[$collector->id] ??= ['id' => $collector->id, 'name' => $collector->name];
            if ($courier !== null && $collector->id !== $courier) {
                continue;
            }

            $received = $this->cents($delivery->cash_received_amount);
            // Courier expenses are entered separately, never withheld from cash receipts.
            $fee = 0;
            $remittance = $received;
            $items = $delivery->items->isEmpty() ? $delivery->order->items : $delivery->items;
            $rows[] = [
                'delivery_date' => $delivery->delivery_date->toDateString(),
                'received_at' => $delivery->cash_received_at->setTimezone(self::TIMEZONE)->format('Y-m-d H:i:s'),
                'order_number' => $delivery->order->number,
                'recipient_name' => trim((string) $delivery->name) ?: trim((string) $delivery->order->name),
                'items' => $items->map(fn ($item): array => ['name' => trim((string) $item->name), 'quantity' => (int) $item->qty])
                    ->filter(fn (array $item): bool => $item['name'] !== '')->values()->all(),
                'status' => $delivery->status,
                'courier_name' => $collector->name,
                'received_cents' => $received,
                'fee_cents' => $fee,
                'remittance_cents' => $remittance,
            ];
            $totals['orders']++;
            $totals['received_cents'] += $received;
            $totals['fee_cents'] += $fee;
            $totals['remittance_cents'] += $remittance;
        }
        $couriers = collect($couriers)->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)->values()->all();

        return compact('from', 'to', 'courier', 'couriers', 'rows', 'totals');
    }

    public function totals(Builder $deliveries, User $actor): array
    {
        abort_unless($actor->isAdmin(), 403);

        return DB::transaction(function () use ($deliveries, $actor): array {
            $hasReceipt = 'cash_received_at IS NOT NULL AND cash_received_amount IS NOT NULL';
            $companyAmount = "((CASE WHEN {$hasReceipt} THEN cash_received_amount ELSE total END) - shipping)";
            $totals = $this->deliveredCashOrders((clone $deliveries)->visibleTo($actor))
                ->selectRaw('COUNT(*) AS orders')
                ->selectRaw("COUNT(*) - COUNT(CASE WHEN {$hasReceipt} THEN 1 END) AS snapshot_orders")
                ->selectRaw("COALESCE(SUM(CASE WHEN {$companyAmount} > 0 THEN ROUND({$companyAmount} * 100, 0) ELSE 0 END), 0) AS amount_cents")
                ->toBase()->first();
            $expected = $this->cashOrders((clone $deliveries)->visibleTo($actor))->ready()
                ->selectRaw('COUNT(*) AS orders')
                ->selectRaw('COALESCE(SUM(CASE WHEN total > shipping THEN ROUND((total - shipping) * 100, 0) ELSE 0 END), 0) AS amount_cents')
                ->toBase()->first();
            $amount = (int) $totals->amount_cents;

            return [
                'orders' => (int) $totals->orders,
                'snapshot_orders' => (int) $totals->snapshot_orders,
                'received_cents' => $amount,
                'fee_cents' => 0,
                'remittance_cents' => $amount,
                'expected_orders' => (int) $expected->orders,
                'expected_cents' => (int) $expected->amount_cents,
            ];
        });
    }

    private function confirmedDeliveries(Builder $query): Builder
    {
        return $this->deliveredCashOrders($query)
            ->whereNotNull('delivered_at')
            ->whereNotNull('cash_received_at')
            ->where('cash_received_amount', '>', 0)
            ->whereColumn('order_deliveries.cash_received_by', 'order_deliveries.courier_id')
            ->whereHas('cashReceivedBy', fn (Builder $collector) => $collector->withRole(User::COURIER));
    }

    private function deliveredCashOrders(Builder $query): Builder
    {
        return $this->cashOrders($query)->where('status', OrderDelivery::DELIVERED);
    }

    private function cashOrders(Builder $query): Builder
    {
        return $query->where('payment', 'cash')
            ->whereHas('order', fn (Builder $order) => $order
                ->where('status', Order::COMPLETED)->where('delivery', 'courier'))
            ->when(Schema::hasTable('procurement_postal_orders'), fn (Builder $query) => $query
                ->whereNotIn('order_id', ProcurementPostalOrder::query()->where('selected', true)->select('order_id')));
    }

    private function cents(string $amount): int
    {
        // Both amount fields are cast to decimal:2 by OrderDelivery.
        return (int) str_replace('.', '', $amount);
    }
}
