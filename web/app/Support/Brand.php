<?php

namespace App\Support;

use App\Support\Localization\Locales;
use Illuminate\Support\Str;

/**
 * What the shop is called (P75) and where its brand files are (P46). The name, the domain and the country are written
 * once, in infra/hosts.conf. Every file is built from the design by `npm run brand` (scripts/brand/build.mjs) and served
 * from our own domain; nothing here points at another host.
 */
final class Brand
{
    public static function name(): string
    {
        return config()->string('northname.shop.name');
    }

    public static function domain(): string
    {
        return config()->string('northname.shop.domain');
    }

    /**
     * The seller's country, two letters.
     */
    public static function country(): string
    {
        return config()->string('northname.shop.country');
    }

    /**
     * What it sells, in one line: for search engines, link previews and the images `npm run brand` draws.
     */
    public static function tagline(): string
    {
        return self::country() === 'FI'
            ? __('Domain names for Finland, Åland and the world')
            : __('Domain names, DNS and renewals in one place');
    }

    /**
     * The shop's nameservers, as `:ns1` and `:ns2` in a text.
     *
     * @return array{ns1: string, ns2: string}
     */
    public static function nameservers(): array
    {
        return [
            'ns1' => config()->string('northname.dns.nameservers.0'),
            'ns2' => config()->string('northname.dns.nameservers.1'),
        ];
    }

    /**
     * A name for a file customers download: "northname-data-2026-12-22.json".
     */
    public static function fileName(string $rest): string
    {
        return (Str::slug(self::name()) ?: 'shop').'-'.$rest;
    }

    /**
     * A text with the shop's name in place of `:brand`. Finnish joins the name to the next word with a hyphen
     * (`:brand-tili`), and puts a space before that hyphen when the name has several words.
     */
    public static function inText(string $text, ?string $locale = null): string
    {
        if (! str_contains($text, ':brand')) {
            return $text;
        }

        $name = self::name();
        $space = ($locale ?? app()->getLocale()) === 'fi' && str_contains($name, ' ') ? ' ' : '';

        return strtr($text, [':brand-' => $name.$space.'-', ':brand' => $name]);
    }

    /** The page background in each theme, for the browser's own UI. */
    public const THEME_COLOR_LIGHT = '#EDF1EF';

    public const THEME_COLOR_DARK = '#0C151A';

    public static function logo(bool $dark = false): string
    {
        return asset('brand/logo-horizontal'.($dark ? '-dark' : '').'.svg');
    }

    public static function mark(bool $dark = false): string
    {
        return asset('brand/mark'.($dark ? '-dark' : '').'.svg');
    }

    /**
     * The logo for emails: a PNG, because mail clients don't render SVG.
     */
    public static function emailLogo(): string
    {
        return asset('brand/email-logo.png');
    }

    public static function icon(string $file): string
    {
        return asset('brand/'.$file);
    }

    /**
     * The link-preview image for a page, in the reader's language.
     */
    public static function socialImage(?string $locale = null): string
    {
        $locale = Locales::supportedOrNull($locale) ?? Locales::supportedOrNull(app()->getLocale()) ?? Locales::default();

        return asset('brand/og-'.$locale.'.png');
    }
}
