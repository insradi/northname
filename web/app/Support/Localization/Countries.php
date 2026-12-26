<?php

namespace App\Support\Localization;

use Collator;
use Illuminate\Support\Facades\Cache;
use libphonenumber\PhoneNumberUtil;
use Locale;

/**
 * Countries for address forms: ISO 3166 codes (every region libphonenumber knows) with names in the page's language
 * from ICU, sorted the way that language sorts.
 */
final class Countries
{
    /**
     * One country's name in the page's language, or its code when ICU doesn't know it.
     */
    public static function name(string $code, ?string $locale = null): string
    {
        $name = Locale::getDisplayRegion('-'.$code, Locales::intl(Locales::supportedOrNull($locale) ?? app()->getLocale()));

        return $name !== '' ? $name : $code;
    }

    /**
     * @return array<string, string> Code => name
     */
    public static function options(?string $locale = null): array
    {
        $locale = Locales::supportedOrNull($locale) ?? app()->getLocale();

        /** @var array<string, string> */
        return Cache::remember("countries:{$locale}", 86400, function () use ($locale): array {
            $intl = Locales::intl($locale);
            $countries = [];

            foreach (PhoneNumberUtil::getInstance()->getSupportedRegions() as $code) {
                if (preg_match('/^[A-Z]{2}$/', $code) === 1) {
                    $name = Locale::getDisplayRegion('-'.$code, $intl);
                    $countries[$code] = $name !== '' ? $name : $code;
                }
            }

            $collator = new Collator($intl);
            uasort($countries, fn (string $a, string $b): int => (int) $collator->compare($a, $b));

            return $countries;
        });
    }
}
