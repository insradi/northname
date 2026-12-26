<?php

namespace App\Http\Controllers;

use App\Guides\EndingPages;
use App\Guides\Guides;
use App\Settings\Groups\BillingSettings;
use App\Support\Localization\LocaleFormat;
use App\Tools\Tool;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;

/**
 * The guides and the page of each ending (P70).
 */
class GuideController
{
    public function __construct(private readonly Guides $guides) {}

    public function index(): View
    {
        $endings = EndingPages::query()->whereIn('name', Guides::endings())->pluck('name')->all();
        // Those listed first everywhere come first here too.
        $featured = array_values(config()->array('northname.storefront.featured_tlds'));
        usort($endings, fn (string $a, string $b): int => [self::place($a, $featured), $a] <=> [self::place($b, $featured), $b]);

        return view('storefront.guides', [
            'guides' => array_map($this->guides->get(...), Guides::GENERAL),
            'endings' => array_combine($endings, array_map($this->guides->ending(...), $endings)),
            'tools' => Tool::cases(),
            'count' => EndingPages::query()->count(),
        ]);
    }

    public function show(string $locale, string $guide): View
    {
        return view('storefront.guide', ['guide' => $this->guides->get($guide)]);
    }

    /**
     * The address has the ending as the DNS writes it, so one written with other letters is sent there.
     */
    public function ending(EndingPages $pages, BillingSettings $billing, string $locale, string $ending): View|RedirectResponse
    {
        $ascii = LocaleFormat::domainToAscii('a.'.$ending);
        $name = $ascii === null ? '' : substr($ascii, 2);
        $tld = EndingPages::query()->where('name', $name)->first() ?? abort(404);

        if ($name !== $ending) {
            return redirect()->route('domains.ending', ['ending' => $name], 301);
        }

        return view('storefront.ending', [
            'page' => $pages->page($tld),
            'others' => EndingPages::others($tld),
            'vatCharged' => $billing->vatEnabled(),
        ]);
    }

    /**
     * @param  list<mixed>  $featured
     */
    private static function place(string $ending, array $featured): int
    {
        $place = array_search($ending, $featured, true);

        return $place === false ? count($featured) : (int) $place;
    }
}
