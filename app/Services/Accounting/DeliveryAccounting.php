<?php

namespace App\Services\Accounting;

use App\Models\Order;
use App\Models\OrderDelivery;
use App\Models\OrderDeliveryItem;
use App\Models\PaymentMethod;
use App\Models\User;
use App\Services\Orders\OrderResponsibility;
use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class DeliveryAccounting
{
    public function data(string $from, string $to, User $actor): array
    {
        $this->validateAccess($from, $to, $actor);

        return DB::transaction(fn () => $this->deliveryReport($from, $to, $actor));
    }

    public function dataForExport(string $from, string $to, User $actor): array
    {
        $this->validateAccess($from, $to, $actor);
        $report = DB::transaction(fn () => $this->deliveryReport($from, $to, $actor, true) + [
            'payroll' => app(OperatorCommissionExportData::class)->period($from, $to),
            'bank_rows' => app(BankPaymentReview::class)->report($from, $to, $actor),
        ]);
        $inputs = app(FinanceSheetInputs::class)->read($from, $to);
        $report['orders'] = $report['orders']->map(function (array $order) use ($inputs): array {
            $deliveryExpense = $inputs['deliveries'][$order['delivery_id']] ?? [];
            $order['courier_cost'] = $deliveryExpense['courier'] ?? null;
            $order['order_other_cost'] = $deliveryExpense['other'] ?? null;
            $order['lines'] = $order['lines']->map(function (array $line) use ($inputs): array {
                $id = $line['item_id'];
                $cost = $inputs['items'][$id] ?? null;
                // A legacy, not-yet-upgraded workbook stores unit costs. Use the
                // delivery snapshot's quantity for that layout only.
                $line['purchase_line_cost'] = $cost !== null && ($inputs['item_cost_is_unit'][$id] ?? true)
                    ? round($cost * (int) $line['qty'], 2) : $cost;

                return $line;
            });

            return $order;
        });
        $report['lines'] = $report['orders']->flatMap(fn (array $order) => $order['lines'])->values();
        $report['sheet_days'] = $inputs['days'];
        $report['sheet_input_warning'] = $inputs['available'] ? null : __('accounting.export.sheet_input_warning');

        return $report;
    }

    private function validateAccess(string $from, string $to, User $actor): void
    {
        if (! $actor->isAdmin()) {
            throw new AuthorizationException;
        }
        $this->validatePeriod($from, $to);
    }

    private function deliveryReport(string $from, string $to, User $actor, bool $export = false): array
    {
        $deliveries = OrderDelivery::query()->visibleTo($actor)
            ->whereDate('delivery_date', '>=', $from)->whereDate('delivery_date', '<=', $to)
            ->whereHas('order', fn (Builder $order) => $order->where('status', '!=', Order::CANCELLED))
            ->where(fn (Builder $query) => $query->where(fn (Builder $ready) => $ready->ready())
                ->orWhere('status', OrderDelivery::DELIVERED))
            ->with(['order', 'items'])
            ->when($export, fn (Builder $query) => $query->with('order.completedBy.user:id,name'))
            ->orderBy('delivery_date')
            ->orderBy(OrderDeliveryItem::select('supplier_name')->whereColumn('order_delivery_id', 'order_deliveries.id')->where('is_active', true)->orderBy('supplier_name')->limit(1))
            ->orderBy('id')->get();
        $responsibilities = $export ? app(OrderResponsibility::class)->forOrders($deliveries->pluck('order')) : [];
        $methods = PaymentMethod::withTranslation()->whereIn('code', $deliveries->pluck('payment')->unique()->all())->get()->keyBy('code');
        $groupsByDate = [];
        $days = [];
        $totals = $this->emptyTotals();
        foreach ($deliveries as $delivery) {
            $date = $delivery->delivery_date->toDateString();
            $state = $delivery->status;
            // Match the delivery board without splitting an order between suppliers.
            $items = $delivery->items->sortBy(fn ($item) => mb_strtolower($item->supplier_name.'|'.$item->warehouse));
            $supplierNames = $items->map(fn ($item) => trim((string) $item->supplier_name))->unique();
            $supplier = $supplierNames->first() ?? '';
            $group = match (true) {
                $supplierNames->count() > 1 => __('delivery.multi_supplier'),
                $supplier === '' => __('delivery.unassigned_supplier'),
                default => $supplier,
            };
            $order = [
                'delivery_id' => $delivery->id, 'order_id' => $delivery->order_id,
                'order_number' => $delivery->order->number, 'delivery_date' => $date, 'status' => $state,
                'supplier_group' => $group,
                'customer_name' => $delivery->name, 'phone' => $delivery->phone, 'city' => $delivery->city, 'address' => $delivery->address,
                'payment' => $delivery->payment, 'payment_label' => $this->paymentLabel($delivery, $methods->get($delivery->payment)),
                'shipping_cents' => $this->cents($delivery->shipping),
                'total_cents' => $this->cents($delivery->total), 'product_revenue_cents' => $this->cents($delivery->subtotal),
                'cash_received_cents' => $state === 'delivered' && $delivery->payment === 'cash'
                    ? $this->cents($delivery->hasCashReceipt() ? $delivery->cash_received_amount : $delivery->total) : 0,
                'lines' => collect(),
            ];
            if ($export) {
                $order['operator_name'] = $responsibilities[$delivery->order_id]['name'] ?? null;
                $order['picked_up'] = $delivery->isPickedUp();
            }
            foreach ($items as $item) {
                $line = [
                    'item_id' => $item->id, 'delivery_id' => $delivery->id, 'order_id' => $delivery->order_id,
                    'order_number' => $order['order_number'], 'delivery_date' => $date, 'status' => $state,
                    'customer_name' => $delivery->name, 'phone' => $delivery->phone,
                    'supplier_name' => $item->supplier_name, 'sku' => $item->sku, 'name' => $item->name,
                    // Keep the selected supplier's historical reference separate
                    // from our internal product SKU. Never infer a missing value.
                    'supplier_sku' => trim((string) $item->supplier_sku),
                    'qty' => $item->qty, 'unit_sale_cents' => $this->cents($item->price), 'sale_cents' => $this->cents($item->sum),
                ];
                $order['lines']->push($line);
            }
            $groupsByDate[$date][$group][] = $order;
            $days[$date] ??= $this->emptyTotals();
            $this->addOrder($totals, $order);
            $this->addOrder($days[$date], $order);
        }
        $orders = collect();
        foreach ($groupsByDate as $groups) {
            uksort($groups, fn ($a, $b) => strnatcasecmp($a, $b));
            foreach ($groups as $entries) {
                foreach ($entries as $order) {
                    $orders->push($order);
                }
            }
        }
        $lines = $orders->flatMap(fn (array $order) => $order['lines'])->values();
        ksort($days);

        return compact('from', 'to', 'orders', 'lines', 'totals', 'days');
    }

    public function validatePeriod(string $from, string $to): void
    {
        Validator::make(compact('from', 'to'), [
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d', 'after_or_equal:from'],
        ])->validate();
        if (CarbonImmutable::parse($from)->diffInDays(CarbonImmutable::parse($to)) > 3660) {
            throw ValidationException::withMessages(['to' => __('accounting.errors.range_too_large')]);
        }
    }

    protected function paymentLabel(OrderDelivery $delivery, ?PaymentMethod $method): string
    {
        $code = (string) $delivery->payment;
        $label = $code === 'cash' ? __('delivery.cash_to_courier') : (trim((string) $method?->name) ?: $code);
        if ($code === 'transfer') {
            // The delivery snapshot is authoritative. A legacy order may hold a bank
            // name that has not been copied to its snapshot yet.
            $bank = trim((string) $delivery->payment_bank);
            if ($bank === '' && $delivery->order->payment === $code) {
                $bank = trim((string) $delivery->order->payment_bank);
            }
            $label .= ' — '.($bank !== '' ? $bank : __('delivery.payment_bank_missing'));
        }

        return $label !== '' ? $label : '—';
    }

    protected function addOrder(array &$totals, array $order): void
    {
        $totals['orders']++;
        $key = ['active' => 'ready_orders', 'delivered' => 'delivered_orders', 'held' => 'held_orders', 'cancelled' => 'cancelled_orders'][$order['status']] ?? null;
        if ($key !== null) {
            $totals[$key]++;
        }
        if (in_array($order['status'], ['active', 'delivered'], true)) {
            $totals['planned_revenue_cents'] += $order['total_cents'];
        }
        if ($order['status'] === 'delivered') {
            $totals['realized_revenue_cents'] += $order['total_cents'];
        }
    }

    protected function emptyTotals(): array
    {
        return array_fill_keys(['orders', 'ready_orders', 'delivered_orders', 'held_orders', 'cancelled_orders',
            'planned_revenue_cents', 'realized_revenue_cents'], 0);
    }

    protected function cents(string $value): int
    {
        [$whole, $decimal] = array_pad(explode('.', $value, 2), 2, '0');

        return (int) $whole * 100 + (int) str_pad($decimal, 2, '0');
    }
}
