<?php

namespace App\Http\Controllers;

use App\Guides\EndingPages;
use App\Models\Tld;
use App\Settings\Groups\BillingSettings;
use App\Storefront\EndingPrices;
use App\Whois\WhoisPrivacy;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * /{locale}/prices (P53): every ending's price to register, renew, move in and restore, and how renewal reminders are
 * sent. ICANN's Expired Registration Recovery Policy has resellers show the renewal and restore fees and the reminder
 * methods on their website (ERRP 4.1.2, 4.2.3).
 */
class PricesController
{
    private const PER_PAGE = 50;

    public function show(Request $request, EndingPrices $prices, BillingSettings $billing): View
    {
        $typed = $request->query('q');
        $search = is_string($typed) ? mb_substr(ltrim(mb_strtolower(trim($typed)), '.'), 0, 63) : '';
        $page = max(1, $request->integer('page', 1));

        $query = Tld::query()
            ->where('is_active', true)
            ->when($search !== '', fn ($query) => $query->where('name', 'like', addcslashes($search, '%_').'%'))
            ->orderByRaw("CASE WHEN name IN ('fi', 'ax') THEN 0 ELSE 1 END")
            ->orderBy('name');

        $total = (clone $query)->count();
        $tlds = $query->forPage($page, self::PER_PAGE)->get();

        // Prices change only when costs or rules do; a few minutes is fresh enough for a list of hundreds of endings.
        // Only what found something is kept, or anybody could fill the cache with searches for nothing (P51).
        $rows = $tlds->isEmpty() ? [] : Cache::remember('storefront:price-list:'.sha1($search.'|'.$page), 600, fn (): array => $tlds->map(fn (Tld $tld): array => [
            'name' => $tld->name,
            'page' => EndingPages::has($tld),
        ] + $prices->of($tld))->all());

        return view('storefront.prices', [
            'rows' => $rows,
            'search' => $search,
            'page' => $page,
            'pages' => max(1, (int) ceil($total / self::PER_PAGE)),
            'vatCharged' => $billing->vatEnabled(),
            'privacy' => WhoisPrivacy::anywhere(),
        ]);
    }
}
