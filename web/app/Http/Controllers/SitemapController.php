<?php

namespace App\Http\Controllers;

use App\Demo\Demo;
use App\Storefront\Sitemap;
use App\Support\Localization\Locales;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;

/**
 * What search engines read first (P70): which pages there are, and which they needn't look at.
 */
class SitemapController
{
    /**
     * Every page in every language, each with its translations. Kept for an hour: with hundreds of endings it is a long list.
     */
    public function sitemap(): Response
    {
        $xml = Cache::remember('storefront:sitemap:'.sha1(url('/')), 3600, function (): string {
            $entries = '';

            foreach (Sitemap::pages() as $addresses) {
                $translations = '';

                foreach ($addresses as $locale => $address) {
                    $translations .= '<xhtml:link rel="alternate" hreflang="'.$locale.'" href="'.e($address).'"/>';
                }

                foreach (Locales::codes() as $locale) {
                    $entries .= '<url><loc>'.e($addresses[$locale]).'</loc>'.$translations."</url>\n";
                }
            }

            return '<?xml version="1.0" encoding="UTF-8"?>'."\n"
                .'<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9" xmlns:xhtml="http://www.w3.org/1999/xhtml">'."\n"
                .$entries."</urlset>\n";
        });

        return response($xml)->header('Content-Type', 'application/xml; charset=utf-8');
    }

    /**
     * Results of the free tools and of searches are made for one reader, and each costs somebody else a question.
     */
    public function robots(): Response
    {
        // A demo isn't for search engines (P76).
        if (Demo::on()) {
            return response("User-agent: *\nDisallow: /\n")->header('Content-Type', 'text/plain; charset=utf-8');
        }

        $lines = ['User-agent: *'];

        foreach (Locales::codes() as $locale) {
            array_push($lines, "Disallow: /{$locale}?q=", "Disallow: /{$locale}/tools/*?", "Disallow: /{$locale}/cart", "Disallow: /{$locale}/checkout");
        }

        array_push($lines, 'Disallow: /account', 'Disallow: /admin', 'Disallow: /r/', '', 'Sitemap: '.route('sitemap'));

        return response(implode("\n", $lines)."\n")->header('Content-Type', 'text/plain; charset=utf-8');
    }
}
