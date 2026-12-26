<?php

namespace App\Payments\PayPal;

/**
 * PayPal writes money as decimal strings ("27.98"); Northname keeps integer cents.
 */
final class PayPalAmount
{
    public static function value(int $cents): string
    {
        return sprintf('%d.%02d', intdiv($cents, 100), $cents % 100);
    }

    /**
     * Cents from a PayPal amount object, or null unless it is a well-formed euro amount.
     */
    public static function euroCents(mixed $amount): ?int
    {
        if (! is_array($amount) || ($amount['currency_code'] ?? null) !== 'EUR') {
            return null;
        }

        $value = $amount['value'] ?? null;

        if (! is_string($value) || preg_match('/^(\d{1,9})(?:\.(\d{1,2}))?$/', $value, $match) !== 1) {
            return null;
        }

        return (int) $match[1] * 100 + (int) str_pad($match[2] ?? '0', 2, '0');
    }
}
