<?php

namespace App\Payments;

/**
 * How to pay a payment request, shown on the order page and in the order email.
 */
final class PaymentInstructions
{
    /**
     * @param  array<string, string>  $details  Label => value, in display order (bank account, reference, …)
     * @param  string|null  $redirectUrl  Where to pay, for gateways with their own payment page (P32–P34)
     */
    public function __construct(
        public readonly string $summary,
        public readonly array $details = [],
        public readonly ?string $redirectUrl = null,
    ) {}
}
