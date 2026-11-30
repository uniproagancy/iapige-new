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
            $fee = $this->cents($delivery->shipping);
            $remittance = $received - $fee;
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

        $totals = $this->confirmedDeliveries((clone $deliveries)->visibleTo($actor))
            ->selectRaw('COUNT(*) AS orders')
            ->selectRaw('COALESCE(SUM(ROUND(cash_received_amount * 100, 0)), 0) AS received_cents')
            ->selectRaw('COALESCE(SUM(ROUND(shipping * 100, 0)), 0) AS fee_cents')
            ->toBase()->first();
        $received = (int) $totals->received_cents;
        $fee = (int) $totals->fee_cents;

        return [
            'orders' => (int) $totals->orders,
            'received_cents' => $received,
            'fee_cents' => $fee,
            'remittance_cents' => $received - $fee,
        ];
    }

    private function confirmedDeliveries(Builder $query): Builder
    {
        return $query->where('status', OrderDelivery::DELIVERED)
            ->where('payment', 'cash')
            ->whereNotNull('delivered_at')
            ->whereNotNull('cash_received_at')
            ->where('cash_received_amount', '>', 0)
            ->whereColumn('order_deliveries.cash_received_by', 'order_deliveries.courier_id')
            ->whereHas('order', fn (Builder $order) => $order
                ->where('status', Order::COMPLETED)->where('delivery', 'courier'))
            ->whereHas('cashReceivedBy', fn (Builder $collector) => $collector->withRole(User::COURIER))
            ->when(Schema::hasTable('procurement_postal_orders'), fn (Builder $query) => $query
                ->whereNotIn('order_id', ProcurementPostalOrder::query()->where('selected', true)->select('order_id')));
    }

    private function cents(string $amount): int
    {
        // Both amount fields are cast to decimal:2 by OrderDelivery.
        return (int) str_replace('.', '', $amount);
    }
}
