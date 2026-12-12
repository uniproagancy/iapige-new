<?php

namespace App\Services\Accounting;

/** Parses only unambiguous, explicitly marked GEL text; never evaluates a formula. */
final class CurrencyTextMoney
{
    public static function parse(mixed $value): ?float
    {
        if (! is_string($value) || strlen($value) > 160 || preg_match('//u', $value) !== 1
            || preg_match('/[\x00-\x1f\x7f]/', $value)) {
            return null;
        }
        $value = trim(str_replace(["\u{00A0}", "\u{202F}", "\u{2009}"], ' ', $value));
        if (preg_match('/\A(?:₾|GEL) *(.+)\z/iuD', $value, $currency) !== 1
            && preg_match('/\A(.+?) *(?:₾|GEL)\z/iuD', $value, $currency) !== 1) {
            return null;
        }
        $amount = trim($currency[1]);
        if (preg_match('/\A([0-9]+)(?:\.([0-9]{1,2}))?\z/D', $amount, $parts) === 1) {
            $whole = $parts[1];
            $fraction = $parts[2] ?? '';
        } elseif (preg_match('/\A([1-9][0-9]{0,2}(?:,[0-9]{3})+)\.([0-9]{2})\z/D', $amount, $parts) === 1
            || preg_match('/\A([1-9][0-9]{0,2}(?: [0-9]{3})+)\.([0-9]{2})\z/D', $amount, $parts) === 1) {
            $whole = str_replace([',', ' '], '', $parts[1]);
            $fraction = $parts[2];
        } else {
            return null;
        }
        $whole = ltrim($whole, '0');
        if (strlen($whole) > 12) {
            return null;
        }
        $cents = (int) $whole * 100 + (int) str_pad($fraction, 2, '0');

        return $cents / 100;
    }

    public static function read(array $cell): ?float
    {
        if (array_key_exists('formulaValue', $cell)) {
            return null;
        }
        $value = $cell['numberValue'] ?? null;
        if (is_int($value) || is_float($value)) {
            return is_finite($value) && $value >= 0 ? (float) $value : null;
        }

        return self::parse($cell['stringValue'] ?? null);
    }
}
