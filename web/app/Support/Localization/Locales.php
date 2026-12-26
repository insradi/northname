<?php

namespace App\Support\Localization;

use Carbon\Carbon;
use Illuminate\Support\Facades\URL;

/**
 * The supported languages (config/northname.php `locales`) and switching the request to one of them.
 */
final class Locales
{
    /** Remembers the visitor's choice. Not encrypted: it holds nothing but "en", "fi" or "sv". */
    public const COOKIE = 'locale';

    public const COOKIE_MINUTES = 60 * 24 * 365;

    /**
     * @return list<string>
     */
    public static function codes(): array
    {
        return array_keys(self::all());
    }

    public static function isSupported(mixed $code): bool
    {
        return self::supportedOrNull($code) !== null;
    }

    /**
     * The value as a supported language code, or null (for cookies, route parameters and other untyped input).
     */
    public static function supportedOrNull(mixed $code): ?string
    {
        return is_string($code) && array_key_exists($code, self::all()) ? $code : null;
    }

    /**
     * The language of whoever hasn't got one. Not `app.locale`: Laravel changes that to the reader's language.
     */
    public static function default(): string
    {
        return self::supportedOrNull(config('app.fallback_locale')) ?? 'en';
    }

    public static function name(string $code): string
    {
        return self::all()[$code]['name'] ?? $code;
    }

    /**
     * The language as staff call it, whose pages are in English: "Finnish".
     */
    public static function englishName(string $code): string
    {
        return (string) \Locale::getDisplayLanguage($code, 'en');
    }

    /**
     * ICU locale for NumberFormatter and Carbon, e.g. fi_FI.
     */
    public static function intl(?string $code = null): string
    {
        $code ??= app()->getLocale();

        return self::all()[$code]['intl'] ?? 'en_IE';
    }

    /**
     * Regular expression alternation for route constraints: en|fi|sv.
     */
    public static function routePattern(): string
    {
        return implode('|', array_map(fn (string $code): string => preg_quote($code, '#'), self::codes()));
    }

    /**
     * A page's address in every language, for search engines: language => address. "x-default" is for whoever speaks none of
     * them: the page in the default language, and for the front page the address that picks a language by itself.
     *
     * @param  array<string, mixed>  $parameters  What the route needs besides the language
     * @return array<string, string>
     */
    public static function addresses(string $route, array $parameters = []): array
    {
        $addresses = [];

        foreach (self::codes() as $code) {
            $addresses[$code] = route($route, ['locale' => $code] + $parameters);
        }

        return $addresses + ['x-default' => $route === 'home' ? url('/') : $addresses[self::default()]];
    }

    /**
     * Switch the application, dates and generated URLs ({locale} route parameter) to this language.
     */
    public static function apply(string $code): void
    {
        app()->setLocale($code);
        Carbon::setLocale($code);
        URL::defaults(['locale' => $code]);
    }

    /**
     * @return array<string, array{name: string, intl: string}>
     */
    private static function all(): array
    {
        /** @var array<string, array{name: string, intl: string}> $locales */
        $locales = config()->array('northname.locales');

        return $locales;
    }
}
