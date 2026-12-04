<?php

namespace App\Services\Payments;

use App\Models\PaymentTransaction;

final class InstallmentBankStatus
{
    public const DISBURSED = 'disbursed';
    public const CREDO_APPLICATION_NOT_FOUND = 'credo_application_not_found';

    public const CONTRACT_SIGNED = 'contract_signed';

    private const DRIVERS = ['tbc-installment', 'bog-installment', 'credo-installment', 'credo-split'];

    // TBC's application approval (2) and disbursement (8) are separate.
    private const TBC_STATES = [
        0 => 'awaiting_customer',
        1 => 'in_review',
        2 => 'bank_approved',
        3 => 'expired',
        4 => 'cancelled',
        5 => 'awaiting_merchant',
        6 => 'declined',
        7 => 'cancelled',
        8 => self::DISBURSED,
        9 => 'awaiting_disbursement',
        10 => 'awaiting_contract',
        11 => 'awaiting_documents',
        12 => 'verifying_documents',
        13 => 'documents_declined',
    ];

    // The legacy BOG endpoint uses installment_status, separate from order status.
    private const BOG_STATES = [
        'success' => self::DISBURSED,
        'unknown' => 'pending',
        'reject' => 'declined',
        'rejected' => 'declined',
        'fail' => 'failed',
        'failed' => 'failed',
        'reverse_success' => 'cancelled',
        'cancelled' => 'cancelled',
    ];

    // BOG's verified payment receipt reports card stages in order_status.key.
    private const CARD_STATES = [
        'created' => 'card_created',
        'processing' => 'card_processing',
        'completed' => 'card_completed',
        'rejected' => 'card_rejected',
        'refund_requested' => 'card_refund_requested',
        'refunded' => 'card_refunded',
        'refunded_partially' => 'card_refunded_partially',
        'auth_requested' => 'card_auth_requested',
        'blocked' => 'card_blocked',
        'partial_completed' => 'card_partial_completed',
        'canceled' => 'card_cancelled',
        'cancelled' => 'card_cancelled',
    ];

    // Both Credo products use the same status codes on their legacy status endpoint.
    private const CREDO_STATES = [
        2 => 'in_review',
        5 => self::DISBURSED,
        6 => 'declined',
        7 => 'cancelled',
        12 => self::CONTRACT_SIGNED,
    ];

    public static function supportsDriver(string $driver): bool
    {
        return in_array($driver, self::DRIVERS, true);
    }

    public static function supportsReplyDriver(string $driver): bool
    {
        return $driver === 'bog-card' || self::supportsDriver($driver);
    }

    public static function labelFor(string $state, ?PaymentTransaction $transaction = null): string
    {
        $key = match ([$transaction?->driver, $state]) {
            ['tbc-installment', 'cancelled'] => match (self::statusCode($transaction->response['last_check']['statusId'] ?? null)) {
                4 => 'tbc_cancelled_by_customer',
                7 => 'tbc_cancelled_by_merchant',
                default => $state,
            },
            ['tbc-installment', self::DISBURSED] => 'tbc_disbursed',
            ['bog-installment', self::DISBURSED] => 'bog_activated',
            ['bog-installment', 'declined'] => 'bog_installment_not_approved',
            ['credo-installment', 'in_review'], ['credo-split', 'in_review'] => 'credo_processing',
            default => $state,
        };

        return __('installment_bank.states.'.$key);
    }

    public static function fromTransaction(PaymentTransaction $transaction, ?string $orderNumber = null): ?string
    {
        $response = $transaction->response ?? [];
        $lastCheck = (array) ($response['last_check'] ?? []);

        return match ($transaction->driver) {
            'tbc-installment' => self::fromTbcResponse($lastCheck),
            'bog-installment' => self::fromBogResponse(
                $lastCheck,
                $orderNumber ?? self::reference($transaction->request['shop_order_id'] ?? null),
                $transaction->external_id,
            ),
            'bog-card' => self::cardStatus(self::cardReceipt($transaction, $orderNumber) ?? []),
            'credo-installment', 'credo-split' => self::fromCredoResponse((array) ($response['status'] ?? [])),
            default => null,
        };
    }

    /** @return array{key: 'expired'|'unknown'|null, text: ?string}|null */
    public static function cardRejection(PaymentTransaction $transaction, ?string $orderNumber = null): ?array
    {
        $receipt = self::cardReceipt($transaction, $orderNumber);
        if ($receipt === null || self::cardStatus($receipt) !== 'card_rejected') {
            return null;
        }

        $reason = self::reasonText($receipt['reject_reason'] ?? null);
        $reasonKey = strtolower($reason ?? '');
        if ($reasonKey === 'expiration') {
            return ['key' => 'expired', 'text' => null];
        }

        if ($reason !== null && $reasonKey !== 'unknown') {
            return ['key' => null, 'text' => $reason];
        }

        $paymentDetail = $receipt['payment_detail'] ?? [];
        $paymentCode = self::statusCode($paymentDetail['code'] ?? null);
        if ($paymentCode === 110) {
            return ['key' => 'expired', 'text' => null];
        }

        $description = self::reasonText($paymentDetail['code_description'] ?? null);
        if ($description === null) {
            return $reasonKey === 'unknown' || $paymentCode === 199 ? ['key' => 'unknown', 'text' => null] : null;
        }

        if (in_array(strtolower($description), ['unknown', 'unknown response'], true)) {
            return ['key' => 'unknown', 'text' => null];
        }

        return ['key' => null, 'text' => $description];
    }

    public static function fromTbcResponse(array $response): ?string
    {
        return self::TBC_STATES[self::statusCode($response['statusId'] ?? null)] ?? null;
    }

    public static function fromBogResponse(array $response, ?string $orderNumber = null, ?string $externalId = null): ?string
    {
        if (! self::matchesBogOrder($response, $orderNumber, $externalId)) {
            return null;
        }

        $status = $response['installment_status'] ?? null;

        return is_string($status) ? (self::BOG_STATES[strtolower(trim($status))] ?? null) : null;
    }

    public static function matchesBogOrder(array $response, ?string $orderNumber, ?string $externalId): bool
    {
        return self::matchesReference($response['shop_order_id'] ?? null, $orderNumber)
            && self::matchesReference($response['order_id'] ?? null, $externalId);
    }

    public static function fromCredoResponse(array $response): ?string
    {
        if (in_array($response['status'] ?? null, [404, '404'], true)
            && is_string($response['message'] ?? null)
            && strtolower(trim($response['message'])) === 'no data'
            && ($response['data'] ?? null) === null) {
            return self::CREDO_APPLICATION_NOT_FOUND;
        }

        if (! in_array($response['status'] ?? null, [200, '200'], true)) {
            return null;
        }

        return self::CREDO_STATES[self::statusCode($response['data'] ?? null)] ?? null;
    }

    public static function transactionStatus(?string $state): ?string
    {
        return match ($state) {
            null, self::DISBURSED, self::CREDO_APPLICATION_NOT_FOUND => null,
            'cancelled' => PaymentTransaction::CANCELLED,
            'declined', 'expired', 'failed' => PaymentTransaction::FAILED,
            default => PaymentTransaction::PENDING,
        };
    }

    private static function cardReceipt(PaymentTransaction $transaction, ?string $orderNumber): ?array
    {
        $receipt = $transaction->response['receipt'] ?? null;
        if ($transaction->driver !== 'bog-card' || ! is_array($receipt)) {
            return null;
        }

        $orderNumber ??= self::reference($transaction->request['external_order_id'] ?? null);
        if (! self::matchesReference($receipt['external_order_id'] ?? null, $orderNumber)
            || ! self::matchesReference($receipt['order_id'] ?? null, $transaction->external_id)) {
            return null;
        }

        return $receipt;
    }

    private static function cardStatus(array $receipt): ?string
    {
        $status = $receipt['order_status']['key'] ?? null;

        return is_string($status) ? (self::CARD_STATES[strtolower(trim($status))] ?? null) : null;
    }

    private static function reasonText(mixed $reason): ?string
    {
        if (! is_string($reason)) {
            return null;
        }

        $plain = strip_tags(html_entity_decode($reason, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $plain = trim(preg_replace('/[\s\p{C}]+/u', ' ', $plain) ?? '');

        return $plain !== '' ? mb_substr($plain, 0, 160, 'UTF-8') : null;
    }

    private static function matchesReference(mixed $received, ?string $expected): bool
    {
        return $received === null || $received === ''
            || ($expected !== null && self::reference($received) === $expected);
    }

    private static function reference(mixed $value): ?string
    {
        return is_string($value) || is_int($value) ? (string) $value : null;
    }

    private static function statusCode(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }

        return is_string($value) && preg_match('/\A[0-9]{1,3}\z/', trim($value)) === 1
            ? (int) $value
            : null;
    }
}
