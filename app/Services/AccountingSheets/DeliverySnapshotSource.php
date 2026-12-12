<?php

declare(strict_types=1);

namespace App\Services\AccountingSheets;

use App\Models\Order;
use App\Models\OrderDelivery;
use App\Models\PaymentMethod;
use App\Services\Orders\OrderResponsibility;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use UnexpectedValueException;

/**
 * Internal, read-only source of delivery positions for the private accounting workbook.
 * Never expose this service through a public route. It intentionally does not reuse
 * DeliveryAccounting: that report omits held/cancelled deliveries and removed items.
 */
final class DeliverySnapshotSource
{
    private const STATUS_LABELS = [
        'pending' => 'ჩასაბარებელი',
        'picked_up' => 'აღებულია',
        'delivered' => 'ჩაბარებულია',
        'held' => 'შეჩერებულია',
        'cancelled' => 'გაუქმებულია',
        'inactive' => 'ამოღებულია',
    ];

    /**
     * Include all deliveries in the inclusive scheduled-date range and previously
     * managed delivery IDs even if they have moved outside it. Missing known IDs
     * are explicitly reported rather than silently converted into cancellations.
     * Sheet positions are removable only after an unrestricted primary-key read
     * confirms their actual deletion (including a soft-deleted owning order).
     * Inactive positions are affirmative tombstones; do not include them in totals.
     * No manual spreadsheet cost or bank markup is computed by this source.
     *
     * @param list<int|string> $knownDeliveryIds
     * @param list<string> $knownLineKeys
     * @return array{from:string,to:string,delivery_ids:list<string>,missing_known_delivery_ids:list<string>,confirmed_deleted_keys:list<string>,lines:list<array<string,mixed>>}
     */
    public function snapshot(string $from, string $to, array $knownDeliveryIds = [], array $knownLineKeys = []): array
    {
        $this->validatePeriod($from, $to);
        $knownPositions = $this->normalizeLineKeys($knownLineKeys);
        $knownIds = $this->normalizeIds(array_values(array_unique(array_merge(
            $this->normalizeIds($knownDeliveryIds), array_column($knownPositions, 'delivery_id')
        ))));

        return DB::transaction(function () use ($from, $to, $knownIds, $knownPositions): array {
            $confirmedDeleted = $this->confirmedDeletedKeys($knownPositions);
            $deletedLookup = array_fill_keys($confirmedDeleted, true);
            // Both allItems() and order() are essential. allItems has no active-only
            // filter, and order() includes soft-deleted orders for reconciliation.
            $deliveries = OrderDelivery::query()
                ->whereDate('delivery_date', '>=', $from)
                ->whereDate('delivery_date', '<=', $to)
                ->with(['order.completedBy.user:id,name', 'allItems'])
                ->get()->keyBy(fn (OrderDelivery $delivery): string => (string) $delivery->getKey());

            // A moved delivery can now belong to another month. Always inspect known
            // IDs too; use bounded parameter batches for database portability.
            foreach (array_chunk($knownIds, 500) as $batch) {
                $unloaded = array_values(array_filter($batch, fn (string $id): bool => ! $deliveries->has($id)));
                if ($unloaded === []) {
                    continue;
                }
                foreach (OrderDelivery::query()->whereIn('id', $unloaded)->with(['order.completedBy.user:id,name', 'allItems'])->get() as $delivery) {
                    $deliveries->put((string) $delivery->getKey(), $delivery);
                }
            }

            $responsibilities = app(OrderResponsibility::class)->forOrders($deliveries->pluck('order'));
            $methods = PaymentMethod::query()->withTranslation('ka')
                ->whereIn('code', $deliveries->pluck('payment')->filter()->unique()->all())
                ->get()->keyBy('code');

            $seen = [];
            $lines = [];
            $deliveries = $deliveries->sort(function (OrderDelivery $a, OrderDelivery $b): int {
                return strcmp($a->delivery_date->toDateString(), $b->delivery_date->toDateString())
                    ?: $a->getKey() <=> $b->getKey();
            });

            foreach ($deliveries as $delivery) {
                $deliveryId = (string) $delivery->getKey();
                $seen[$deliveryId] = true;
                $order = $delivery->order;
                // A trashed order is a deletion, not a cancelled order. The
                // delivery and its items may still exist for restoration/history.
                // Never create or keep source rows for such orders.
                if ($order === null || $order->trashed()) {
                    continue;
                }
                $date = $delivery->delivery_date->toDateString();
                $status = $this->deliveryStatus($delivery, $order);
                $first = true;
                $payment = (string) $delivery->payment;
                $paymentLabel = $this->paymentLabel($delivery, $order, $methods->get($payment));
                $city = trim((string) $delivery->city);
                $address = $this->customerAddress($city, trim((string) $delivery->address));
                $operator = trim((string) ($responsibilities[$order->id]['name'] ?? ''));

                foreach ($delivery->allItems->sortBy('id', SORT_NUMERIC) as $item) {
                    $active = (bool) $item->is_active;
                    $lineStatus = $active ? $status : 'inactive';
                    $firstLine = $active && $first;
                    if ($firstLine) {
                        $first = false;
                    }
                    $qty = (int) $item->qty;
                    if ($active && $qty < 1) {
                        throw new UnexpectedValueException('Active delivery item has invalid quantity.');
                    }

                    $itemId = (string) $item->getKey();
                    $key = 'delivery:'.$deliveryId.':line:'.$itemId;
                    if (isset($deletedLookup[$key])) {
                        // Direct identity reads and relation reads should agree
                        // inside the same transaction; fail closed on divergence.
                        throw new UnexpectedValueException('Delivery position changed during source snapshot. Retry.');
                    }
                    $lines[] = [
                        'key' => $key,
                        'delivery_id' => $deliveryId,
                        'item_id' => $itemId,
                        'order_id' => (string) $delivery->order_id,
                        'order_number' => trim((string) $order?->number),
                        'date' => $date,
                        'status' => $lineStatus,
                        'status_label' => self::STATUS_LABELS[$lineStatus],
                        'active' => $active,
                        'customer_name' => trim((string) $delivery->name),
                        'phone' => trim((string) $delivery->phone),
                        'address' => $address,
                        'city' => $city,
                        'payment_code' => $payment,
                        'payment_label' => $paymentLabel,
                        'supplier_name' => trim((string) $item->supplier_name),
                        'operator_name' => $operator,
                        // The site's internal product SKU is not the supplier SKU.
                        'supplier_sku' => trim((string) $item->supplier_sku),
                        'product_sku' => trim((string) $item->sku),
                        'product_name' => trim((string) $item->name),
                        'qty' => $qty,
                        'unit_sale_cents' => $this->cents((string) $item->price),
                        // Shipping is customer-paid, not the user's manual courier cost.
                        // Assign it to the first ACTIVE position once, never tombstones.
                        'customer_shipping_cents' => $firstLine ? $this->cents((string) $delivery->shipping) : 0,
                        // A confirmed receipt may differ from today's order/item prices.
                        // Keep its full amount, including customer shipping, only once.
                        'cash_received_cents' => $firstLine && $lineStatus === 'delivered' && $payment === 'cash'
                            ? $this->cents((string) ($delivery->hasCashReceipt() ? $delivery->cash_received_amount : $delivery->total)) : 0,
                        'first_line' => $firstLine,
                    ];
                }
            }

            return [
                'from' => $from,
                'to' => $to,
                'delivery_ids' => array_map('strval', array_keys($seen)),
                'missing_known_delivery_ids' => array_values(array_filter($knownIds, fn (string $id): bool => ! isset($seen[$id]))),
                'confirmed_deleted_keys' => $confirmedDeleted,
                'lines' => $lines,
            ];
        });
    }

    private function deliveryStatus(OrderDelivery $delivery, ?Order $order): string
    {
        if ($delivery->status === OrderDelivery::CANCELLED || $order?->status === Order::CANCELLED) {
            return 'cancelled';
        }
        if ($order === null) {
            // Fail closed; missing relational data must not contribute to revenue.
            return 'held';
        }
        if ($delivery->status === OrderDelivery::DELIVERED) {
            return 'delivered';
        }
        if ($delivery->status !== OrderDelivery::ACTIVE
            || ! $delivery->is_eligible
            || $order->status !== Order::COMPLETED
            || ($delivery->getAttributes()['suspended_at'] ?? null) !== null) {
            return 'held';
        }

        return $delivery->isPickedUp() ? 'picked_up' : 'pending';
    }

    private function paymentLabel(OrderDelivery $delivery, ?Order $order, ?PaymentMethod $method): string
    {
        $code = (string) $delivery->payment;
        // The scheduler's CLI locale need not be Georgian. Choose the workbook's
        // language explicitly, matching the delivery screen.
        $label = $code === 'cash' ? __('delivery.cash_to_courier', [], 'ka')
            : (trim((string) $method?->translate('ka')?->getAttribute('name')) ?: $code);
        if ($code === 'transfer') {
            $bank = trim((string) $delivery->payment_bank);
            if ($bank === '' && $order?->payment === $code) {
                $bank = trim((string) $order->payment_bank);
            }
            $label .= ' — '.($bank !== '' ? $bank : __('delivery.payment_bank_missing', [], 'ka'));
        }

        return $label !== '' ? $label : '—';
    }

    private function customerAddress(string $city, string $street): string
    {
        if ($city === '' || $street === '') {
            return $city === '' ? $street : $city;
        }
        // A stored address sometimes already begins with the city. Avoid doubling it.
        if (preg_match('/^'.preg_quote($city, '/').'(?:$|[\s,.;\/\-–—])/iu', $street) === 1) {
            return $street;
        }

        return $city.', '.$street;
    }

    private function cents(string $amount): int
    {
        // Decimal columns are cast to fixed-point strings. Never introduce binary
        // floating rounding or silently turn malformed monetary data into zero.
        if (preg_match('/^(\d{1,12})(?:\.(\d{1,2}))?$/D', $amount, $parts) !== 1) {
            throw new UnexpectedValueException('Invalid delivery monetary amount.');
        }

        return ((int) $parts[1]) * 100 + (int) str_pad($parts[2] ?? '', 2, '0');
    }

    private function validatePeriod(string $from, string $to): void
    {
        foreach ([$from, $to] as $value) {
            $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
            if ($date === false || $date->format('Y-m-d') !== $value) {
                throw new InvalidArgumentException('Invalid delivery snapshot date.');
            }
        }
        if ($from > $to || CarbonImmutable::parse($from)->diffInDays(CarbonImmutable::parse($to)) > 3660) {
            throw new InvalidArgumentException('Invalid delivery snapshot period.');
        }
    }

    /** @return list<string> */
    private function normalizeIds(array $ids): array
    {
        if (count($ids) > 100000) {
            throw new InvalidArgumentException('Too many managed delivery IDs in a single snapshot.');
        }
        $normalized = [];
        foreach ($ids as $id) {
            if ((! is_int($id) && ! is_string($id)) || preg_match('/^[1-9][0-9]{0,18}$/D', (string) $id) !== 1) {
                throw new InvalidArgumentException('Invalid managed delivery ID.');
            }
            $normalized[(string) $id] = true;
        }

        return array_map('strval', array_keys($normalized));
    }

    /** @return array<string,array{delivery_id:string,item_id:string}> */
    private function normalizeLineKeys(array $keys): array
    {
        if (count($keys) > 100000) {
            throw new InvalidArgumentException('Too many managed delivery positions in a single snapshot.');
        }
        $normalized = [];
        foreach ($keys as $key) {
            if (! is_string($key) || preg_match('/^delivery:([1-9][0-9]{0,18}):line:([1-9][0-9]{0,18})$/D', $key, $parts) !== 1) {
                throw new InvalidArgumentException('Invalid managed delivery position key.');
            }
            $normalized[$key] = ['delivery_id' => $parts[1], 'item_id' => $parts[2]];
        }

        return $normalized;
    }

    /**
     * Confirm deletions independently of period filters, eager-loaded relations,
     * delivery status, eligibility, or any reporting/model/global scope. A failed
     * database read aborts the entire snapshot. Raw rows are queried solely by PK.
     *
     * @param array<string,array{delivery_id:string,item_id:string}> $positions
     * @return list<string>
     */
    private function confirmedDeletedKeys(array $positions): array
    {
        if ($positions === []) {
            return [];
        }

        $deliveries = [];
        foreach (array_chunk(array_values(array_unique(array_column($positions, 'delivery_id'))), 500) as $batch) {
            $rows = DB::table('order_deliveries as d')->leftJoin('orders as o', 'o.id', '=', 'd.order_id')
                ->useWritePdo()->whereIn('d.id', $batch)
                ->get(['d.id as delivery_id', 'd.order_id as order_reference_id', 'o.id as owning_order_id', 'o.deleted_at as order_deleted_at']);
            foreach ($rows as $row) {
                $deliveries[(string) $row->delivery_id] = $row;
            }
        }

        $items = [];
        foreach (array_chunk(array_values(array_unique(array_column($positions, 'item_id'))), 500) as $batch) {
            foreach (DB::table('order_delivery_items')->useWritePdo()->whereIn('id', $batch)->get(['id', 'order_delivery_id']) as $row) {
                $items[(string) $row->id] = (string) $row->order_delivery_id;
            }
        }

        $deleted = [];
        foreach ($positions as $key => $position) {
            $deliveryId = $position['delivery_id'];
            $itemId = $position['item_id'];
            if (isset($items[$itemId]) && $items[$itemId] !== $deliveryId) {
                // Conflicting identities are not proof of deletion. Do not
                // destroy a workbook record when its key is inconsistent.
                throw new UnexpectedValueException('A managed delivery position has conflicting ownership. No changes made.');
            }
            $delivery = $deliveries[$deliveryId] ?? null;
            // The installation migration requires order_id, but an altered /
            // legacy nullable schema might contain a delivery with no parent
            // reference. A NULL reference alone proves no deletion; retain
            // the workbook line for review rather than destroying manual costs.
            $referencedParentMissing = $delivery !== null
                && $delivery->order_reference_id !== null
                && $delivery->owning_order_id === null;
            if ($delivery === null || $referencedParentMissing || $delivery->order_deleted_at !== null || ! isset($items[$itemId])) {
                $deleted[] = $key;
            }
        }

        return $deleted;
    }
}
