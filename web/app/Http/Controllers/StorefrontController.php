<?php

namespace App\Http\Controllers;

use App\Enums\PriceAction;
use App\MailForwarding\EmailForwards;
use App\Models\Tld;
use App\Pricing\PriceQuoter;
use App\Storefront\DomainSearchService;
use App\Storefront\Registrars;
use App\Whois\PrivacyTexts;
use App\Whois\WhoisPrivacy;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class StorefrontController
{
    private const PRICES_SHOWN = 10;

    public function __construct(
        private readonly DomainSearchService $search,
        private readonly PriceQuoter $prices,
    ) {}

    public function home(Request $request): View
    {
        // A name to search for at once, from a link: "…/en?q=example.com" (P65). The page of an ending (P70) sends its ending
        // along, for a name written without one.
        $query = $request->query('q');
        $ending = $request->query('ending');

        if (is_string($query) && is_string($ending) && trim($query) !== '' && ! str_contains($query, '.')) {
            $query = trim($query).'.'.ltrim(trim($ending), '.');
        }

        $pricing = [];

        // The first few: every ending there is stands on the price list, hundreds of them.
        foreach ($this->search->orderedTlds()->take(self::PRICES_SHOWN) as $tld) {
            $pricing[] = [
                'tld' => $tld->name,
                'direct' => DomainSearchService::isDirect($tld),
                'register' => $this->prices->quote($tld, PriceAction::Register, 1)?->priceCents,
                'renew' => $this->prices->quote($tld, PriceAction::Renew, 1)?->priceCents,
                'transfer' => $this->prices->quote($tld, PriceAction::Transfer, 1)?->priceCents,
            ];
        }

        $published = array_filter($pricing, fn (array $row): bool => $row['register'] !== null) !== [];

        return view('storefront.home', [
            'query' => is_string($query) ? Str::limit(trim($query), 253, '') : '',
            'pricing' => $pricing,
            'endings' => Tld::query()->where('is_active', true)->count(),
            'pricesPublished' => $published,
            'direct' => Registrars::direct(),
            'directText' => Registrars::directText(),
            'partnerEndings' => array_slice(array_column(array_filter($pricing, fn (array $row): bool => ! $row['direct']), 'tld'), 0, 6),
            'privacy' => WhoisPrivacy::anywhere(),
            // Web and email forwarding (P61, P62): only where a service box does them.
            'forwards' => EmailForwards::offered(),
        ]);
    }

    public function domainRules(): View
    {
        return view('storefront.domain-rules', [
            // WHOIS privacy (P67), where any ending sold here allows it, and those that don't.
            'privacy' => WhoisPrivacy::anywhere(),
            'without' => PrivacyTexts::endingsWithout(),
        ]);
    }
}
