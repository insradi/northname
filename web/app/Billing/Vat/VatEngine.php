<?php

namespace App\Billing\Vat;

use App\Enums\ContactType;
use App\Enums\VatScheme;
use App\Models\Account;
use App\Models\Contact;
use App\Models\Order;
use App\Settings\Groups\BillingSettings;
use App\Support\Brand;
use RuntimeException;

/**
 * Which VAT applies to a sale (P35). Domain registration is an electronically supplied service, so:
 *
 * - **VAT switched off** (a seller who isn't registered for it): no VAT, whoever the customer is.
 * - **Customer in the seller's own country** (SHOP_COUNTRY in infra/hosts.conf, P75): that country's rate.
 * - **Business in another EU country with a VAT ID that VIES confirms:** reverse charge, 0 %.
 * - **Anyone else in the EU:** the customer's own country's rate, reported through OSS.
 * - **Outside the EU:** outside the scope of EU VAT.
 *
 * Every decision carries the evidence it was made on, and it is stored on the invoice.
 */
class VatEngine
{
    public function __construct(
        private readonly BillingSettings $settings,
        private readonly VatRates $rates,
        private readonly Vies $vies,
    ) {}

    public function forOrder(Order $order, ?string $ip = null): VatDecision
    {
        $account = $order->account()->first();
        $contact = $order->contact()->first();

        return $this->decide($account, $contact, $ip);
    }

    public function decide(?Account $account, ?Contact $contact, ?string $ip = null): VatDecision
    {
        $country = strtoupper($contact === null ? '' : (string) $contact->country_code);
        $vatId = $account === null ? null : $this->normalizeVatId((string) $account->getAttribute('vat_id'));
        $isBusiness = $contact?->getAttribute('type') === ContactType::Organization || $vatId !== null;

        $evidence = array_filter([
            'billing_country' => $country ?: null,
            'customer_type' => $isBusiness ? 'business' : 'person',
            'vat_id' => $vatId,
            'ip' => $ip,
            'decided_at' => now()->toIso8601String(),
        ], fn (mixed $value): bool => $value !== null);

        if (! $this->settings->vatEnabled()) {
            return new VatDecision(VatScheme::None, 0, $country ?: Brand::country(), $evidence + ['reason' => 'vat_switched_off']);
        }

        // These are the EU's rules. A seller outside the EU needs others, so refuse rather than charge a wrong tax.
        if (! VatRates::isEuCountry(Brand::country())) {
            throw new RuntimeException('VAT can only be charged for a seller in the EU. Switch it off in Settings → Billing, or correct SHOP_COUNTRY in infra/hosts.conf.');
        }

        if ($country === '' || ! VatRates::isEuCountry($country)) {
            return new VatDecision(VatScheme::NonEu, 0, $country ?: 'XX', $evidence + ['reason' => 'outside_eu']);
        }

        if ($country === Brand::country()) {
            return new VatDecision(VatScheme::Domestic, $this->rates->standardBp($country), $country, $evidence + ['reason' => 'domestic']);
        }

        if ($isBusiness && $vatId !== null) {
            $check = $this->vies->check($vatId);
            $evidence['vies'] = $check->evidence();

            if ($check->valid && $check->countryMatches($country)) {
                return new VatDecision(VatScheme::ReverseCharge, 0, $country, $evidence + ['reason' => 'eu_business_reverse_charge']);
            }

            $evidence['reason'] = $check->reachable ? 'vat_id_not_valid' : 'vies_unreachable';
        }

        // Everyone else in the EU: the customer's own rate, declared through the One Stop Shop.
        return new VatDecision(VatScheme::Oss, $this->rates->standardBp($country), $country, $evidence + ['reason' => $evidence['reason'] ?? 'eu_consumer_oss']);
    }

    /**
     * "FI12345678" from "fi 1234 5678"; null when it can't be one.
     */
    public function normalizeVatId(?string $vatId): ?string
    {
        $value = strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', (string) $vatId));

        return preg_match('/^[A-Z]{2}[A-Z0-9]{2,13}$/', $value) === 1 ? $value : null;
    }
}
