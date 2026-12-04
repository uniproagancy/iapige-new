<?php

namespace App\Services\Payments;

use App\Models\Order;
use App\Models\PaymentMethod;
use App\Models\PaymentTransaction;
use App\Services\Payments\Drivers\BogInstallment;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/** Read-only presentation of the latest reply for an order's current bank. */
final class InstallmentBankReply
{
    public const SUMMARY_STATES = ['processing', 'issued', 'rejected', 'application_not_found'];

    public const STATES = [
        'awaiting_customer', 'in_review', 'bank_approved', 'awaiting_merchant',
        'awaiting_disbursement', 'awaiting_contract', 'awaiting_documents',
        'verifying_documents', 'documents_declined', 'contract_signed',
        'disbursed', 'expired', 'declined', 'cancelled', 'failed', 'pending',
        'started', InstallmentBankStatus::CREDO_APPLICATION_NOT_FOUND, 'unknown', 'no_reply',
    ];

    public const CARD_STATES = [
        'card_created', 'card_processing', 'card_completed', 'card_rejected',
        'card_refund_requested', 'card_refunded', 'card_refunded_partially',
        'card_auth_requested', 'card_blocked', 'card_partial_completed',
        'card_cancelled', 'card_started', 'card_unknown', 'card_no_reply',
    ];

    /** @return array<int, array<string, mixed>> */
    public function forOrders(Collection $orders, ?Collection $methods = null): array
    {
        $methods ??= PaymentMethod::query()->get(['code', 'driver', 'installment_type']);
        $drivers = $this->drivers($methods);
        $eligible = $orders->filter(fn (Order $order) => isset($drivers[$order->payment]));

        if ($eligible->isEmpty()) {
            return [];
        }

        $latest = $this->latestMatchingIds($eligible, $methods, $drivers);

        $transactions = PaymentTransaction::query()
            ->whereIn('id', $latest)
            ->get(['id', 'order_id', 'driver', 'external_id', 'request', 'response', 'redirect_url', 'checked_at', 'created_at'])
            ->keyBy(fn (PaymentTransaction $transaction) => $transaction->order_id.':'.$transaction->driver);

        $replies = [];
        foreach ($eligible as $order) {
            $transaction = $transactions->get($order->id.':'.$drivers[$order->payment]);
            $replies[(int) $order->id] = $this->present($order, $transaction, $drivers[$order->payment]);
        }

        return $replies;
    }

    /** Select exactly the attempt shown by the current bank/subtype badge, including terminal attempts. */
    public function latestTransaction(Order $order, ?Collection $methods = null): ?PaymentTransaction
    {
        $methods ??= PaymentMethod::query()->get(['code', 'driver', 'installment_type']);
        $drivers = $this->drivers($methods);
        if (! isset($drivers[$order->payment])) {
            return null;
        }

        return PaymentTransaction::query()
            ->whereIn('id', $this->latestMatchingIds(collect([$order]), $methods, $drivers))
            ->first();
    }

    private function latestMatchingIds(Collection $eligible, Collection $methods, array $drivers): Builder
    {
        $bogTypes = $methods->where('driver', 'bog-installment')
            ->mapWithKeys(fn (PaymentMethod $method) => [$method->code => $method->installment_type ?: BogInstallment::STANDARD])
            ->all();

        return PaymentTransaction::query()->selectRaw('MAX(id)')
            ->where(function (Builder $matches) use ($eligible, $drivers, $bogTypes): void {
                foreach ($eligible->groupBy(fn (Order $order) => $drivers[$order->payment]) as $driver => $group) {
                    $matches->orWhere(function (Builder $attempts) use ($driver, $group, $bogTypes): void {
                        $attempts->where('driver', $driver)
                            ->whereIntegerInRaw('order_id', $group->pluck('id')->map(fn ($id) => (int) $id)->all());

                        if ($driver === 'bog-installment') {
                            $attempts->where(function (Builder $types) use ($group, $bogTypes): void {
                                foreach ($group->groupBy(fn (Order $order) => $bogTypes[$order->payment]) as $type => $typedOrders) {
                                    $types->orWhere(function (Builder $typed) use ($type, $typedOrders): void {
                                        $typed->whereIntegerInRaw('order_id', $typedOrders->pluck('id')->map(fn ($id) => (int) $id)->all())
                                            ->where(function (Builder $subtype) use ($type): void {
                                                // Older attempts did not persist the subtype. Retain
                                                // their valid replies, but never use a known other type.
                                                $subtype->where('request->installment_type', $type)
                                                    ->orWhereNull('request->installment_type')
                                                    ->orWhere('request->installment_type', '');
                                            });
                                    });
                                }
                            });
                        }
                    });
                }
            })->groupBy('order_id', 'driver');

    }

    /**
     * Classify lean candidate rows before pagination, using the same classifier as
     * the badges. Batches avoid loading the whole orders/transactions history.
     *
     * @return list<int>
     */
    public function matchingOrderIds(Builder $orders, string $state): array
    {
        $summaryFilter = in_array($state, self::SUMMARY_STATES, true);
        if (! $summaryFilter && ! in_array($state, [...self::STATES, ...self::CARD_STATES], true)) {
            return [];
        }

        $methods = PaymentMethod::query()->get(['code', 'driver', 'installment_type']);
        $drivers = $this->drivers($methods);
        if ($drivers === []) {
            return [];
        }

        $ids = [];
        (clone $orders)->setEagerLoads([])->reorder()
            ->select(['orders.id', 'orders.number', 'orders.payment', 'orders.is_paid'])
            ->whereIn('orders.payment', array_keys($drivers))
            ->chunkById(400, function (Collection $batch) use (&$ids, $state, $methods, $summaryFilter): void {
                foreach ($this->forOrders($batch, $methods) as $id => $reply) {
                    if ($reply[$summaryFilter ? 'summary' : 'state'] === $state) {
                        $ids[] = (int) $id;
                    }
                }
            }, 'orders.id', 'id');

        return $ids;
    }

    /** @return array<string, string> */
    private function drivers(?Collection $methods): array
    {
        return ($methods ?? PaymentMethod::query()->get(['code', 'driver', 'installment_type']))
            ->filter(fn (PaymentMethod $method) => InstallmentBankStatus::supportsReplyDriver((string) $method->driver))
            ->mapWithKeys(fn (PaymentMethod $method) => [$method->code => $method->driver])
            ->all();
    }

    /** @return array<string, mixed> */
    private function present(Order $order, ?PaymentTransaction $transaction, string $driver): array
    {
        $state = $transaction ? InstallmentBankStatus::fromTransaction($transaction, $order->number) : null;
        $known = $state !== null;

        if ($state === null) {
            $credo = in_array($driver, ['credo-installment', 'credo-split'], true);
            $state = match (true) {
                $credo => isset($transaction?->response['status']) ? 'unknown' : 'no_reply',
                $transaction?->checked_at !== null => 'unknown',
                $transaction !== null && ($transaction->external_id || $transaction->redirect_url) => 'started',
                default => 'no_reply',
            };
            if ($driver === 'bog-card') {
                $state = 'card_'.$state;
            }
        }

        $tone = match ($state) {
            'disbursed', 'card_completed' => 'success',
            'declined', 'documents_declined', 'cancelled', 'failed', 'expired', 'card_rejected', 'card_cancelled' => 'danger',
            'bank_approved', 'contract_signed', 'card_refunded', 'card_partial_completed' => 'info',
            InstallmentBankStatus::CREDO_APPLICATION_NOT_FOUND, 'unknown', 'no_reply', 'card_unknown', 'card_no_reply' => 'secondary',
            default => 'warning',
        };

        // Refund requests and partial captures/refunds are not binary payment
        // verdicts. Retain their exact bank stage without claiming local unpaid.
        $bankPaid = match ($state) {
            'disbursed', 'card_completed' => true,
            InstallmentBankStatus::CREDO_APPLICATION_NOT_FOUND, 'card_refund_requested', 'card_refunded_partially', 'card_partial_completed' => null,
            default => false,
        };

        $rejectionReason = null;
        if ($state === 'card_rejected' && $transaction) {
            $rejection = InstallmentBankStatus::cardRejection($transaction, $order->number);
            $rejectionReason = match ($rejection['key'] ?? null) {
                'expired' => __('installment_bank.rejection.expired'),
                'unknown' => __('installment_bank.rejection.unknown'),
                default => $rejection['text'] ?? null,
            };
        }

        return [
            'state' => $state,
            'summary' => match ($state) {
                'in_review', 'bank_approved', 'awaiting_merchant', 'awaiting_disbursement',
                'awaiting_contract', 'awaiting_documents', 'verifying_documents', 'contract_signed',
                'pending', 'card_processing', 'card_auth_requested', 'card_blocked' => 'processing',
                'disbursed', 'card_completed' => 'issued',
                'declined', 'card_rejected' => 'rejected',
                InstallmentBankStatus::CREDO_APPLICATION_NOT_FOUND => 'application_not_found',
                default => null,
            },
            'label' => InstallmentBankStatus::labelFor($state, $transaction),
            'tone' => $tone,
            'known' => $known,
            'checked_at' => $transaction?->checked_at?->format('d.m.Y H:i'),
            'started_at' => $transaction?->created_at?->format('d.m.Y H:i'),
            'approval_not_payment' => in_array($state, ['bank_approved', 'contract_signed', 'awaiting_disbursement', 'card_auth_requested', 'card_blocked'], true),
            'local_paid' => (bool) $order->is_paid,
            'payment_conflict' => $known && $bankPaid !== null && (bool) $order->is_paid !== $bankPaid,
            'rejection_reason' => $rejectionReason,
        ];
    }
}
