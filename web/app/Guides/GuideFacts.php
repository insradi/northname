<?php

namespace App\Guides;

use App\Enums\PriceAction;
use App\Enums\RegistryBackend;
use App\MailForwarding\EmailForwards;
use App\Models\Tld;
use App\Pricing\PriceQuoter;
use App\Storefront\Registrars;
use Illuminate\Support\HtmlString;

/**
 * The facts in the guides (P70) that depend on how the shop is set up: which endings it registers itself, and whether it
 * can forward email. A guide names them as `:direct_transfers`; one that doesn't apply is empty.
 */
final class GuideFacts
{
    public function __construct(private readonly PriceQuoter $prices) {}

    /**
     * @return array<string, string|HtmlString>
     */
    public function all(): array
    {
        $direct = Registrars::directText();
        $endings = Registrars::direct();
        $forwards = EmailForwards::offered();

        return [
            'transfer_times' => implode(' ', array_filter([
                in_array('fi', $endings, true) ? __('A .fi domain moves within minutes.') : null,
                in_array('ax', $endings, true) ? __('An .ax domain is moved by hand, usually within a working day.') : null,
                __('Most others take up to five days, or less if your present registrar lets you approve the move.'),
            ])),
            'transfer_signed' => in_array('fi', $endings, true)
                ? __('One thing to know about a .fi domain with DNSSEC: it arrives here without its DS record. It works all the same, and you can switch DNSSEC on again.')
                : '',
            'direct_transfers' => $direct === null ? '' : __('For :endings no year is added, and the domain keeps its expiry date.', ['endings' => $direct]).($this->freeToMove() ? ' '.__('Moving it costs nothing.') : ''),
            'forwarding_choice' => $forwards
                ? new HtmlString('<strong>'.e(__('Forwarding')).'.</strong> '.e(__('The messages go on to a mailbox you already have, such as one at Gmail. That comes with the domain and costs nothing more. To write from your own address as well, you need one of the two above.')))
                : '',
            'forwarding_steps' => $forwards ? __('Forwarding is set up on the domain’s page, under Email: write the address, such as info, and the mailbox it goes to. We put the records in the DNS for you, and the mailbox’s reader confirms once that they want the messages.') : '',
        ];
    }

    /**
     * Whether every ending the shop registers itself moves here for nothing.
     */
    private function freeToMove(): bool
    {
        $endings = Tld::query()->where('is_active', true)->whereIn('backend', [RegistryBackend::FiEpp, RegistryBackend::AxManual])->get();

        return $endings->isNotEmpty() && $endings->every(fn (Tld $tld): bool => $this->prices->quote($tld, PriceAction::Transfer, 1)?->priceCents === 0);
    }
}
