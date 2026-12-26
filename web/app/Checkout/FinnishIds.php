<?php

namespace App\Checkout;

use DateTimeImmutable;

/**
 * Checks for Finnish identifiers that Traficom validates too, so a typo is caught at checkout instead of failing the
 * registration after payment.
 */
final class FinnishIds
{
    private const CHECK_CHARACTERS = '0123456789ABCDEFHJKLMNPRSTUVWXY';

    /** Century signs: '+' for the 1800s, '-' and U–Y for the 1900s, A–F for the 2000s (since 2023). */
    private const CENTURIES = ['+' => 1800, '-' => 1900, 'Y' => 1900, 'X' => 1900, 'W' => 1900, 'V' => 1900, 'U' => 1900, 'A' => 2000, 'B' => 2000, 'C' => 2000, 'D' => 2000, 'E' => 2000, 'F' => 2000];

    /**
     * A Finnish personal identity code (henkilötunnus), e.g. 031294-311W: a real date and a matching check character.
     */
    public static function isPersonalIdentityCode(string $value): bool
    {
        $value = strtoupper(trim($value));

        if (preg_match('/^(\d{2})(\d{2})(\d{2})([-+A-FU-Y])(\d{3})([0-9A-Y])$/', $value, $m) !== 1) {
            return false;
        }

        $year = self::CENTURIES[$m[4]] + (int) $m[3];

        if (! checkdate((int) $m[2], (int) $m[1], $year) || new DateTimeImmutable(sprintf('%04d-%02d-%02d', $year, $m[2], $m[1])) > new DateTimeImmutable) {
            return false;
        }

        return self::CHECK_CHARACTERS[(int) ($m[1].$m[2].$m[3].$m[5]) % 31] === $m[6];
    }

    /**
     * A Finnish business ID (Y-tunnus), e.g. 2834721-7.
     */
    public static function isBusinessId(string $value): bool
    {
        if (preg_match('/^(\d{7})-(\d)$/', trim($value), $m) !== 1) {
            return false;
        }

        $sum = 0;

        foreach ([7, 9, 10, 5, 8, 4, 2] as $i => $weight) {
            $sum += (int) $m[1][$i] * $weight;
        }

        $remainder = $sum % 11;

        return $remainder !== 1 && (int) $m[2] === ($remainder === 0 ? 0 : 11 - $remainder);
    }
}
