<?php

declare(strict_types=1);

namespace App\Services\Accounting;

use App\Models\Order;
use App\Models\OrderDelivery;
use App\Models\User;
use App\Services\Orders\OperatorSalesReport;
use App\Services\Orders\OrderResponsibility;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

final class OperatorCommissionExportData
{
    public function __construct(private readonly OperatorSalesReport $sales) {}

    /** @return list<array{operator_id:int,operator_name:string,orders:int,base_cents:int,commission_cents:int}> */
    public function period(string $from, string $to): array
    {
        $excludedDeliveries = OrderDelivery::query()->selectRaw('1')
            ->whereColumn('order_deliveries.order_id', 'orders.id')
            ->where(fn (Builder $delivery) => $delivery->where('order_deliveries.status', OrderDelivery::CANCELLED)
                ->orWhere(fn (Builder $held) => $held->held()));

        // The report identifies the final completion and applies the business-day timezone.
        $orders = $this->sales->query($from, $to)
            ->whereNull('orders.deleted_at')
            ->where('orders.status', Order::COMPLETED)
            ->where('orders.is_paid', true)
            ->whereRaw(OrderResponsibility::idSql('completion').' IS NOT NULL')
            ->whereNotExists($excludedDeliveries->toBase())
            ->reorder();

        // The report's inactive flag includes manually suspended deliveries. This selects
        // payable orders individually so cancellations cannot reduce unrelated sales.
        $payable = DB::query()->fromSub($orders->toBase(), 'payable_orders')
            ->where('is_inactive', 0)
            ->select('completed_by_id', 'completed_by_name')
            ->selectRaw('COUNT(*) AS order_count, SUM(commissionable_products_cents) AS base_cents')
            ->groupBy('completed_by_id', 'completed_by_name')
            ->get()
            ->map(function (object $row): array {
                $operatorId = (int) $row->completed_by_id;
                $base = (int) $row->base_cents;
                $rate = OperatorSalesReport::COMMISSION_BPS;

                return [
                    'operator_id' => $operatorId,
                    'operator_name' => $row->completed_by_name ?? __('operator_sales.former_operator').' #'.$operatorId,
                    'orders' => (int) $row->order_count,
                    'base_cents' => $base,
                    // Round once per operator for the selected period, in integer cents.
                    'commission_cents' => intdiv($base, 10000) * $rate + intdiv(($base % 10000) * $rate + 5000, 10000),
                ];
            })->keyBy('operator_id');

        // Keep current operators on the payroll even when their period has no payable sale.
        $end = CarbonImmutable::parse($to, 'Asia/Tbilisi')->startOfDay()->addDay()
            ->setTimezone(config('app.timezone', 'UTC'))->format('Y-m-d H:i:s');
        $operators = User::withRole(User::OPERATOR)->where('created_at', '<', $end)->get(['id', 'name']);
        foreach ($operators as $operator) {
            if (! $payable->has($operator->id)) {
                $payable->put($operator->id, [
                    'operator_id' => (int) $operator->id,
                    'operator_name' => (string) $operator->name,
                    'orders' => 0,
                    'base_cents' => 0,
                    'commission_cents' => 0,
                ]);
            }
        }

        return $payable->sortBy([['operator_name', 'asc'], ['operator_id', 'asc']])->values()->all();
    }
}
