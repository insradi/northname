<?php

namespace App\Support\Localization;

use Carbon\CarbonInterface;
use NumberFormatter;

/**
 * Money, dates and domain names as customers should see them in their language. Blade directives (registered in
 * AppServiceProvider): money($cents), date($date), dateTime($date) and domain($asciiName), each written with an at-sign.
 */
final class LocaleFormat
{
    /**
     * Where Carbon's own format doesn't fit our sentences: its Finnish date starts with the weekday ("Voimassa tiistai
     * 22. joulukuuta 2026 alkaen"), and its Finnish date and time leave out the year.
     */
    private const FORMATS = [
        'fi_FI' => ['LL' => 'D. MMMM[ta] YYYY', 'LLL' => 'D. MMMM[ta] YYYY [klo] HH.mm'],
    ];

    /**
     * 123450 → "€1,234.50" (en), "1 234,50 €" (fi, sv).
     */
    public static function money(int $cents, string $currency = 'EUR', ?string $locale = null): string
    {
        $formatter = new NumberFormatter(Locales::intl($locale), NumberFormatter::CURRENCY);
        $formatted = $formatter->formatCurrency($cents / 100, $currency);

        return is_string($formatted) ? $formatted : number_format($cents / 100, 2, '.', '').' '.$currency;
    }

    /**
     * Basis points → "20%" (en), "20 %" (fi, sv), "12.5%".
     */
    public static function percent(int $basisPoints, ?string $locale = null): string
    {
        $formatter = new NumberFormatter(Locales::intl($locale), NumberFormatter::PERCENT);
        $formatter->setAttribute(NumberFormatter::MAX_FRACTION_DIGITS, 2);
        $formatted = $formatter->format($basisPoints / 10000);

        return is_string($formatted) ? $formatted : ($basisPoints / 100).' %';
    }

    /**
     * "16 September 2026" (en), "16. syyskuuta 2026" (fi), "16 september 2026" (sv).
     */
    public static function date(CarbonInterface $date, ?string $locale = null): string
    {
        return self::iso($date, 'LL', $locale);
    }

    /**
     * "16 September 2026 14:30" (en), "16. syyskuuta 2026 klo 14.30" (fi), "16 september 2026 kl. 14:30" (sv).
     */
    public static function dateTime(CarbonInterface $date, ?string $locale = null): string
    {
        return self::iso($date, 'LLL', $locale);
    }

    /**
     * Stored ASCII (punycode) name → what people read: xn--pkaupunki-v2aa.fi → pääkaupunki.fi.
     */
    public static function domain(string $ascii): string
    {
        $unicode = idn_to_utf8(strtolower($ascii), IDNA_DEFAULT, INTL_IDNA_VARIANT_UTS46);

        return is_string($unicode) && $unicode !== '' ? $unicode : $ascii;
    }

    /**
     * What people type → the ASCII name to store and send to registries, or null when it isn't a valid name.
     */
    public static function domainToAscii(string $input): ?string
    {
        $name = mb_strtolower(rtrim(trim($input), '.'));

        if ($name === '') {
            return null;
        }

        $info = [];
        $ascii = idn_to_ascii($name, IDNA_NONTRANSITIONAL_TO_ASCII, INTL_IDNA_VARIANT_UTS46, $info);

        if (! is_string($ascii) || $ascii === '' || ($info['errors'] ?? 0) !== 0) {
            return null;
        }

        $ascii = strtolower($ascii);
        $labels = explode('.', $ascii);

        // ICU accepts things DNS doesn't (spaces, underscores): hostname rules per label, 253 characters in total.
        if (strlen($ascii) > 253 || count($labels) < 2) {
            return null;
        }

        foreach ($labels as $label) {
            // D: without it, a label may end in a line break.
            if (preg_match('/^[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/D', $label) !== 1) {
                return null;
            }
        }

        return $ascii;
    }

    private static function iso(CarbonInterface $date, string $format, ?string $locale): string
    {
        $intl = Locales::intl($locale);

        return $date->copy()->settings(['locale' => $intl])->isoFormat(self::FORMATS[$intl][$format] ?? $format);
    }
}
