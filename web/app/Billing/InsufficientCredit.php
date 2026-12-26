<?php

namespace App\Billing;

use RuntimeException;

class InsufficientCredit extends RuntimeException
{
    public function __construct(public readonly int $balanceCents, public readonly int $neededCents)
    {
        parent::__construct("Account credit {$balanceCents} is less than the {$neededCents} needed.");
    }
}
