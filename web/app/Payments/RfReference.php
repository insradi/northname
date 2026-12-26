<?php

namespace App\Payments;

use InvalidArgumentException;

/**
 * International creditor references (ISO 11649, "RF references") for bank transfers.
 *
 * The reference is built on a Finnish national reference number (a base number plus a 7-3-1 check digit), so Finnish
 * banks accept either form and the bank statement import (P36) can match both.
 */
final class RfReference
{
    /**
     * The RF reference for a positive base number, without spaces (e.g. 100000 → "RF021000009").
     */
    public static function forNumber(int $base): string
    {
        if ($base < 100) {
            throw new InvalidArgumentException('A reference base needs at least three digits.');
        }

        $national = self::national((string) $base);

        return 'RF'.self::checkDigits($national).$national;
    }

    /**
     * The Finnish national reference number: the base followed by its 7-3-1 check digit.
     */
    public static function national(string $base): string
    {
        if (preg_match('/^\d{3,19}$/', $base) !== 1) {
            throw new InvalidArgumentException('A national reference base has 3 to 19 digits.');
        }

        $weights = [7, 3, 1];
        $sum = 0;

        foreach (array_reverse(str_split($base)) as $position => $digit) {
            $sum += (int) $digit * $weights[$position % 3];
        }

        return $base.((10 - $sum % 10) % 10);
    }

    /**
     * The RF form of a Finnish national reference the customer may have paid with instead (P36's bank import).
     * Leading zeros, which banks pad statements with, are dropped first.
     */
    public static function fromNational(string $national): string
    {
        $digits = ltrim((string) preg_replace('/\D/', '', $national), '0');

        if (preg_match('/^\d{4,20}$/', $digits) !== 1) {
            throw new InvalidArgumentException('A national reference has 4 to 20 digits.');
        }

        return 'RF'.self::checkDigits($digits).$digits;
    }

    public static function isValid(string $reference): bool
    {
        $reference = self::normalize($reference);

        if (preg_match('/^RF\d{2}[0-9A-Z]{1,21}$/', $reference) !== 1) {
            return false;
        }

        return self::mod97(substr($reference, 4).substr($reference, 0, 4)) === 1;
    }

    /**
     * Upper case without spaces, the way references are stored and compared.
     */
    public static function normalize(string $reference): string
    {
        return strtoupper((string) preg_replace('/\s+/', '', $reference));
    }

    /**
     * Groups of four, the way banks print it: "RF02 1000 009".
     */
    public static function format(string $reference): string
    {
        return implode(' ', str_split(self::normalize($reference), 4));
    }

    private static function checkDigits(string $reference): string
    {
        return str_pad((string) (98 - self::mod97($reference.'RF00')), 2, '0', STR_PAD_LEFT);
    }

    /**
     * Letters become numbers (A = 10 … Z = 35); the remainder is computed piecewise to stay within integers.
     */
    private static function mod97(string $value): int
    {
        $digits = '';

        foreach (str_split($value) as $character) {
            $digits .= ctype_alpha($character) ? (string) (ord($character) - 55) : $character;
        }

        $remainder = 0;

        foreach (str_split($digits, 7) as $chunk) {
            $remainder = (int) ($remainder.$chunk) % 97;
        }

        return $remainder;
    }
}
