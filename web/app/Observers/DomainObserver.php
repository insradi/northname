<?php

namespace App\Observers;

use App\Enums\DomainStatus;
use App\Models\Domain;
use App\Security\SecurityAlerts;

/**
 * A domain that leaves for another registrar is a hijack alert (P49), whatever noticed it: the transfer-away poll,
 * a later registry sync or a person in the admin panel.
 */
class DomainObserver
{
    public function __construct(private readonly SecurityAlerts $alerts) {}

    public function updated(Domain $domain): void
    {
        if ($domain->wasChanged('status') && $domain->status === DomainStatus::TransferredOut) {
            $this->alerts->transferredAway($domain);
        }
    }
}
