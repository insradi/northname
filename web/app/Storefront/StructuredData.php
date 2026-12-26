<?php

namespace App\Storefront;

use App\Support\Brand;
use Illuminate\Support\HtmlString;

/**
 * What a page is about, for search engines (P70): schema.org's vocabulary as JSON-LD, in a script element that nothing runs.
 * It says only what the page itself says to people.
 */
final class StructuredData
{
    /**
     * @param  array<string, mixed>  ...$things
     */
    public static function script(array ...$things): HtmlString
    {
        // The angle brackets are written in another way, so that no text can end the element.
        $json = json_encode(['@context' => 'https://schema.org', '@graph' => array_values($things)], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP);

        return new HtmlString('<script type="application/ld+json">'.$json.'</script>');
    }

    /**
     * The shop and its site, for the front page.
     *
     * @return array<string, mixed>
     */
    public static function shop(): array
    {
        return self::seller() + ['logo' => Brand::icon('icon-512.png'), 'description' => Brand::tagline()];
    }

    /**
     * Where a page is on the site: name => address, from the top to the page itself.
     *
     * @param  array<string, string>  $path
     * @return array<string, mixed>
     */
    public static function breadcrumbs(array $path): array
    {
        $items = [];

        foreach ($path as $name => $address) {
            $items[] = ['@type' => 'ListItem', 'position' => count($items) + 1, 'name' => $name, 'item' => $address];
        }

        return ['@type' => 'BreadcrumbList', 'itemListElement' => $items];
    }

    /**
     * A registration somebody can order, with its price for the first year. Without one there is nothing on offer.
     *
     * @return array<string, mixed>
     */
    public static function registration(string $name, string $description, string $address, ?int $priceCents): array
    {
        return array_filter([
            '@type' => 'Service',
            'name' => $name,
            'description' => $description,
            'url' => $address,
            'provider' => self::seller(),
            'offers' => $priceCents === null ? null : [
                '@type' => 'Offer',
                'price' => number_format($priceCents / 100, 2, '.', ''),
                'priceCurrency' => 'EUR',
                'url' => $address,
            ],
        ]);
    }

    /**
     * A guide.
     *
     * @return array<string, mixed>
     */
    public static function article(string $title, string $description, string $address): array
    {
        return ['@type' => 'Article', 'headline' => $title, 'description' => $description, 'url' => $address, 'inLanguage' => app()->getLocale(), 'author' => self::seller(), 'publisher' => self::seller()];
    }

    /**
     * One of the free tools.
     *
     * @return array<string, mixed>
     */
    public static function tool(string $name, string $description, string $address): array
    {
        return [
            '@type' => 'WebApplication',
            'name' => $name,
            'description' => $description,
            'url' => $address,
            'applicationCategory' => 'UtilitiesApplication',
            'operatingSystem' => 'Any',
            'inLanguage' => app()->getLocale(),
            'offers' => ['@type' => 'Offer', 'price' => '0', 'priceCurrency' => 'EUR'],
            'provider' => self::seller(),
        ];
    }

    /**
     * @return array{'@type': string, name: string, url: string}
     */
    private static function seller(): array
    {
        return ['@type' => 'Organization', 'name' => Brand::name(), 'url' => url('/')];
    }
}
