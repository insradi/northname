<?php

namespace App\Renewals;

/**
 * One run of renewals and expiry (P42), hourly (`domains:renewals`): first the calendar moves domains that have
 * expired or run out of grace, then automatic renewal pays for what is due, and last the notices go out — after the
 * renewals, so a domain that was just renewed isn't reminded.
 */
class Renewals
{
    public function __construct(
        private readonly ExpiryWatch $watch,
        private readonly AutoRenewals $autoRenewals,
        private readonly RenewalNotices $notices,
    ) {}

    /**
     * @return array{expired: int, redemption: int, deleted: int, renewed: int, short: int, notices: int}
     */
    public function run(): array
    {
        $moved = $this->watch->run();
        $renewed = $this->autoRenewals->run();

        return $moved + $renewed + ['notices' => $this->notices->run()];
    }
}
