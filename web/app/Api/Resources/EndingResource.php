<?php

namespace App\Api\Resources;

use App\ClientArea\NameserverInput;
use App\Enums\PriceAction;
use App\Models\Tld;
use App\Portfolio\TransferList;
use App\Pricing\PriceQuoter;

/**
 * An ending and its prices (Shapes: Ending).
 */
final class EndingResource
{
    public function __construct(private readonly PriceQuoter $prices) {}

    /**
     * @return array<string, mixed>
     */
    public function of(Tld $tld): array
    {
        $renewals = $this->prices->quotes($tld, PriceAction::Renew);
        $renew = $renewals[1] ?? null;
        // Nothing is sold without a price for keeping it (P72).
        $sold = $renew !== null;
        $transfer = $sold ? $this->prices->quote($tld, PriceAction::Transfer, 1) : null;
        $restore = (int) $tld->getAttribute('redemption_period_days') === 0 ? null : $this->prices->quote($tld, PriceAction::Restore, 1);

        return [
            'name' => $tld->name,
            'register' => DomainResource::prices($sold ? $this->prices->quotes($tld, PriceAction::Register) : []),
            'renew' => DomainResource::prices($renewals),
            'transfer_cents' => $transfer?->priceCents,
            'transfer_years' => $transfer === null ? null : TransferList::years($tld),
            'restore_cents' => $restore === null || $renew === null ? null : $restore->priceCents + $renew->priceCents,
            'currency' => 'EUR',
            'dnssec' => (bool) $tld->getAttribute('supports_dnssec'),
            'holder_privacy' => $tld->supports_privacy,
            'most_nameservers' => NameserverInput::most($tld),
            'other_characters' => $tld->supports_idn && filled($tld->idn_characters) ? $tld->idn_characters : null,
        ];
    }
}
