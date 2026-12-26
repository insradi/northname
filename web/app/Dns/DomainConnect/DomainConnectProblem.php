<?php

namespace App\Dns\DomainConnect;

use RuntimeException;

/**
 * A Domain Connect link can't be followed (P63). The message is in the customer's language; `returnUrl` takes them
 * back to the service with Domain Connect's error parameters, when the service may be returned to at all.
 */
class DomainConnectProblem extends RuntimeException
{
    public function __construct(string $message, public readonly ?string $returnUrl = null)
    {
        parent::__construct($message);
    }
}
