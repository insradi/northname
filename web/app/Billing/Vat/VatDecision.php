<?php

namespace App\Billing\Vat;

use App\Enums\VatScheme;

/**
 * What VAT applies to one sale, and why (P35). The evidence is stored on the invoice: a tax authority may ask years
 * later why a rate was used, and "the customer said so" is not an answer.
 */
final readonly class VatDecision
{
    /**
     * @param  int  $rateBp  Basis points: 2550 = 25.5 %
     * @param  array<string, mixed>  $evidence
     */
    public function __construct(
        public VatScheme $scheme,
        public int $rateBp,
        public string $countryCode,
        public array $evidence = [],
        public ?string $note = null,
    ) {}

    public function vatCentsFor(int $netCents): int
    {
        return (int) round($netCents * $this->rateBp / 10000);
    }

    /**
     * The line customers see on the invoice when no VAT is charged.
     */
    public function wording(): ?string
    {
        return match ($this->scheme) {
            VatScheme::None => __('No VAT charged.'),
            VatScheme::ReverseCharge => __('Reverse charge: VAT to be accounted for by the recipient (EU VAT Directive 2006/112/EC, Article 196).'),
            VatScheme::NonEu => __('Outside the scope of EU VAT: the customer is outside the EU.'),
            default => null,
        };
    }
}
