<?php

namespace App\Listeners;

use App\Security\SecurityAlerts;
use Laravel\Fortify\Events\TwoFactorAuthenticationDisabled;

/**
 * A customer turning off their second factor is a hijack alert (P49): the customer and the owners and technical
 * members of their accounts hear of it. Staff sign-ins use the admin panel's own two-factor setup and aren't covered.
 */
class AlertOnTwoFactorDisabled
{
    public function __construct(private readonly SecurityAlerts $alerts) {}

    public function handle(TwoFactorAuthenticationDisabled $event): void
    {
        if (! $event->user->is_staff) {
            $this->alerts->twoFactorDisabled($event->user, byStaff: false);
        }
    }
}
