<?php

namespace App\Security;

use App\Enums\ApiErrorCode;
use RuntimeException;

/**
 * Something a security action can't do, said in words fit to show (P49). Customer-facing messages are translated;
 * the ones only staff see, in the admin panel, are plain English like the rest of it. The customer API (P74) gives the
 * reason as a code beside it.
 */
class SecurityProblem extends RuntimeException
{
    public function __construct(string $message, public readonly ?ApiErrorCode $reason = null)
    {
        parent::__construct($message);
    }
}
