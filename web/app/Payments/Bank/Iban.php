<?php

namespace App\Payments\Bank;

/**
 * An account number as banks write it (ISO 13616). Its two check digits catch a typo, so money doesn't go to nobody, or to
 * somebody else (P51).
 */
final class Iban
{
    public static function tidy(string $iban): string
    {
        return strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $iban));
    }

    public static function isValid(string $iban): bool
    {
        $iban = self::tidy($iban);

        if (preg_match('/^[A-Z]{2}\d{2}[A-Z0-9]{10,30}$/D', $iban) !== 1) {
            return false;
        }

        // The country and the check digits go to the end, a letter counts as two digits (A is 10), and the whole leaves 1 over 97.
        $remainder = 0;

        foreach (str_split(substr($iban, 4).substr($iban, 0, 4)) as $character) {
            $remainder = ctype_alpha($character)
                ? ($remainder * 100 + ord($character) - 55) % 97
                : ($remainder * 10 + (int) $character) % 97;
        }

        return $remainder === 1;
    }
}
