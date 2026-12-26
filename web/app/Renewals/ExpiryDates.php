<?php

namespace App\Renewals;

use App\Enums\DomainStatus;
use App\Models\Domain;
use App\Models\Tld;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;

/**
 * A domain's expiry calendar (P42), from its expiry date and its ending's rules in the catalogue:
 *
 * - **grace period** (`tlds.grace_period_days`): after expiry it can still be renewed at the usual price;
 * - **redemption** (`tlds.redemption_period_days`): after that only a restore brings it back, at the restore price;
 * - then the registry deletes it.
 *
 * .fi and .ax have a month of grace and no redemption (Act 917/2014 § 169). An ending whose periods the catalogue
 * doesn't know gives no dates after expiry: the domain stays "expired" and staff are asked to fill them in, rather
 * than the customer being told a guess.
 *
 * Automatic renewal starts `northname.renewals.lead_days` before expiry, per registry: time for retries, a manual .ax
 * task, or an OVH task to finish.
 */
final readonly class ExpiryDates
{
    public function __construct(
        public CarbonImmutable $expiresAt,
        public ?int $graceDays,
        public ?int $redemptionDays,
        public int $leadDays,
    ) {}

    public static function for(Domain $domain): ?self
    {
        $expires = $domain->getAttribute('expires_at');
        $tld = $domain->tld()->first();

        if (! $expires instanceof CarbonInterface || ! $tld instanceof Tld) {
            return null;
        }

        return new self(
            CarbonImmutable::instance($expires),
            self::days($tld->getAttribute('grace_period_days')),
            self::days($tld->getAttribute('redemption_period_days')),
            self::leadDays($tld),
        );
    }

    public static function leadDays(Tld $tld): int
    {
        return config()->integer('northname.renewals.lead_days.'.$tld->backend->value, config()->integer('northname.renewals.default_lead_days'));
    }

    /**
     * Whether the catalogue says how long the registry keeps the domain after expiry.
     */
    public function knowsPeriods(): bool
    {
        return $this->graceDays !== null && $this->redemptionDays !== null;
    }

    /**
     * When automatic renewal is tried first.
     */
    public function autoRenewFrom(): CarbonImmutable
    {
        return $this->expiresAt->subDays($this->leadDays);
    }

    /**
     * The end of the grace period: until then an expired domain is renewed at the usual price.
     */
    public function renewBy(): ?CarbonImmutable
    {
        return $this->graceDays === null ? null : $this->expiresAt->addDays($this->graceDays);
    }

    /**
     * The end of redemption, for endings that have one.
     */
    public function restoreBy(): ?CarbonImmutable
    {
        $renewBy = $this->renewBy();

        if ($renewBy === null || $this->redemptionDays === null || $this->redemptionDays === 0) {
            return null;
        }

        return $renewBy->addDays($this->redemptionDays);
    }

    /**
     * The last moment the domain can be kept, by renewing or restoring it.
     */
    public function keptUntil(): ?CarbonImmutable
    {
        return $this->knowsPeriods() ? ($this->restoreBy() ?? $this->renewBy()) : null;
    }

    /**
     * Where the calendar puts the domain at this moment. Without known periods an expired domain stays expired.
     */
    public function statusAt(CarbonInterface $now): DomainStatus
    {
        if ($now->lessThan($this->expiresAt)) {
            return DomainStatus::Active;
        }

        $renewBy = $this->renewBy();

        if (! $this->knowsPeriods() || $renewBy === null || $now->lessThan($renewBy)) {
            return DomainStatus::Expired;
        }

        $restoreBy = $this->restoreBy();

        return $restoreBy !== null && $now->lessThan($restoreBy) ? DomainStatus::Redemption : DomainStatus::Deleted;
    }

    /**
     * Whole days from today to the expiry date (UTC calendar days); negative once it has passed.
     */
    public function daysLeft(CarbonInterface $now): int
    {
        return (int) CarbonImmutable::instance($now)->startOfDay()->diffInDays($this->expiresAt->startOfDay(), false);
    }

    private static function days(mixed $value): ?int
    {
        return is_numeric($value) ? max(0, (int) $value) : null;
    }
}
