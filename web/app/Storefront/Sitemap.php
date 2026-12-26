<?php

namespace App\Storefront;

use App\Guides\EndingPages;
use App\Guides\Guides;
use App\Support\Localization\Locales;
use App\Tools\Tool;

/**
 * Every page search engines are invited to (P70), each in all languages: /sitemap.xml. A new public page goes in here, unless
 * it is one people only reach from somewhere (the cart, the checkout, forms about one thing).
 */
final class Sitemap
{
    /** Pages without anything of their own in the address. */
    private const PAGES = [
        'home', 'prices', 'guides', 'tools', 'domain-rules', 'developers', 'support.create', 'legal.contact', 'legal.terms',
        'legal.refunds', 'legal.privacy', 'legal.cookies', 'legal.abuse', 'abuse.create', 'withdraw',
    ];

    /**
     * Each page once: its address in every language, as Locales::addresses() gives them.
     *
     * @return iterable<array<string, string>>
     */
    public static function pages(): iterable
    {
        foreach (self::PAGES as $route) {
            yield Locales::addresses($route);
        }

        foreach (Guides::GENERAL as $guide) {
            yield Locales::addresses('guides.show', ['guide' => $guide]);
        }

        foreach (Tool::cases() as $tool) {
            yield Locales::addresses($tool->route());
        }

        foreach (EndingPages::query()->orderBy('name')->pluck('name') as $ending) {
            yield Locales::addresses('domains.ending', ['ending' => $ending]);
        }
    }
}
