<?php

namespace App\Checkout;

use App\Enums\ApiErrorCode;
use RuntimeException;

/**
 * Why an order could not be placed, in words for the customer (already translated). Nothing was saved. The customer API (P74)
 * gives the reason as a code beside it, and the name it is about.
 */
final class CheckoutProblem extends RuntimeException
{
    public function __construct(string $message, public readonly ?ApiErrorCode $reason = null, public readonly ?string $domain = null)
    {
        parent::__construct($message);
    }
}
