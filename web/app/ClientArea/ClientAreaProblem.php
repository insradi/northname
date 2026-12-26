<?php

namespace App\ClientArea;

use App\Enums\ApiErrorCode;
use RuntimeException;

/**
 * Something a customer asked for in the client area can't be done (P40). The message is already in their language
 * and is shown to them as it is, like a CheckoutProblem. The customer API (P74) gives the reason as a code beside it.
 */
class ClientAreaProblem extends RuntimeException
{
    public function __construct(string $message, public readonly ?ApiErrorCode $reason = null)
    {
        parent::__construct($message);
    }
}
