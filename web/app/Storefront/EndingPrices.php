<?php

namespace App\Storefront;

use App\Enums\PriceAction;
use App\Models\Tld;
use App\Pricing\PriceQuoter;

/**
 * What an ending costs, as customers see it on the price list (P53) and on the ending's own page (P70).
 */
final class EndingPrices
{
    public function __construct(private readonly PriceQuoter $prices) {}

    /**
     * In cents, for one year. Null where the ending has no such step, or it can't be ordered now.
     *
     * @return array{register: ?int, renew: ?int, transfer: ?int, restore: ?int}
     */
    public function of(Tld $tld): array
    {
        return [
            'register' => $this->prices->quote($tld, PriceAction::Register, 1)?->priceCents,
            'renew' => $this->prices->quote($tld, PriceAction::Renew, 1)?->priceCents,
            'transfer' => $this->prices->quote($tld, PriceAction::Transfer, 1)?->priceCents,
            'restore' => $this->restore($tld),
        ];
    }

    /**
     * What each period costs altogether to register: years => cents.
     *
     * @return array<int, int>
     */
    public function periods(Tld $tld): array
    {
        return array_map(fn ($quote): int => $quote->priceCents, $this->prices->quotes($tld, PriceAction::Register));
    }

    /**
     * What restoring from redemption costs, as the client area charges it (DomainRestores): the restore fee and a year's
     * renewal. Null for endings without redemption (.fi, .ax) or without a price.
     */
    private function restore(Tld $tld): ?int
    {
        if ((int) $tld->getAttribute('redemption_period_days') === 0) {
            return null;
        }

        $restore = $this->prices->quote($tld, PriceAction::Restore, 1);
        $renew = $this->prices->quote($tld, PriceAction::Renew, 1);

        return $restore === null || $renew === null ? null : $restore->priceCents + $renew->priceCents;
    }
}
