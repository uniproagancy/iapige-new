<?php

declare(strict_types=1);

namespace App\Services\AccountingSheets;

final class MonthlyOrderBankReview
{
    public const HEADER = 'შემოწმების სტატუსი';

    public const PENDING = 'pending';
    public const CONFIRMED = 'confirmed';
    public const REJECTED = 'rejected';
    public const NOT_APPLICABLE = 'not_applicable';

    public const LABELS = [
        self::PENDING => 'შესამოწმებელია',
        self::CONFIRMED => 'ჩარიცხულია',
        self::REJECTED => 'არ ჩარიცხულა',
        self::NOT_APPLICABLE => 'არ ვრცელდება',
    ];

    /** @return list<string> */
    public static function decisionOptions(): array
    {
        return [self::LABELS[self::PENDING], self::LABELS[self::CONFIRMED], self::LABELS[self::REJECTED]];
    }

    public static function codeForLabel(string $label): ?string
    {
        $code = array_search($label, self::LABELS, true);

        return $code === false ? null : $code;
    }

    /** The worksheet tracks all non-cash receipts, including methods the site does not gate. */
    public static function reportStatus(array $entry): string
    {
        $status = $entry['status'] ?? self::PENDING;
        $code = strtolower(trim((string) ($entry['payment_code'] ?? '')));
        $label = trim((string) ($entry['payment_label'] ?? ''));
        if (in_array($entry['delivery_status'] ?? null, ['cancelled', 'inactive'], true)
            || ($entry['type'] ?? null) === 'cash'
            || in_array($code, ['cash', 'cod', 'cash_on_delivery', 'cash_to_courier'], true)
            || in_array($label, ['გადახდა კურიერთან', 'ადგილზე გადახდა', 'გადახდა ადგილზე'], true)
            || $entry === []) {
            return self::NOT_APPLICABLE;
        }

        return in_array($status, [self::CONFIRMED, self::REJECTED], true) ? $status : self::PENDING;
    }

    public static function cell(array $entry): ?array
    {
        return $entry === [] ? null : ['stringValue' => self::LABELS[self::reportStatus($entry)]];
    }
}
