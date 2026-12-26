<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * What a notice to every customer is about (P56). The kind decides how long before the day customers have to hear of it, and
 * who hears.
 */
enum CustomerNoticeKind: string implements HasLabel
{
    /** The terms change: 30 days before, as they promise. */
    case Terms = 'terms';

    /** The shop closes down: two weeks before, by law for a .fi registrar (Act 917/2014 § 165). */
    case Closing = 'closing';

    /** An authority forbids us to register or change domains: at once, by the same section. */
    case Prohibited = 'prohibited';

    /** Something free of charge ends: 30 days before, as the terms promise. */
    case Feature = 'feature';

    case Maintenance = 'maintenance';

    /** A security incident: without delay (Cybersecurity Act § 14, GDPR art. 34). */
    case Incident = 'incident';

    case Other = 'other';

    public function getLabel(): string
    {
        return match ($this) {
            self::Terms => 'The terms change',
            self::Closing => 'The shop closes down',
            self::Prohibited => 'An authority has stopped our registrations',
            self::Feature => 'Something free of charge ends',
            self::Maintenance => 'Maintenance',
            self::Incident => 'A security incident',
            self::Other => 'Something else',
        };
    }

    /**
     * How many days before the day it takes effect customers must have it, or null when nothing says so.
     */
    public function leastDays(): ?int
    {
        $days = config()->array('northname.notices.least_days')[$this->value] ?? null;

        return is_int($days) ? $days : null;
    }

    /**
     * Whether it is about a day, which the text then has to name.
     */
    public function needsDate(): bool
    {
        return in_array($this, [self::Terms, self::Closing, self::Feature], true);
    }

    /**
     * Whether accounts opened before that day hear of it too: they agreed to something that is about to change.
     */
    public function reachesLaterAccounts(): bool
    {
        return $this->needsDate();
    }

    /**
     * Holders who aren't in the account lose the most when nobody looks after their domains any more.
     */
    public function concernsHolders(): bool
    {
        return in_array($this, [self::Closing, self::Prohibited], true);
    }

    /**
     * Who in an account hears of it.
     *
     * @return list<AccountRole>
     */
    public function roles(): array
    {
        return $this === self::Incident ? [AccountRole::Owner, AccountRole::Technical] : [AccountRole::Owner];
    }

    /**
     * Whether there is a usual text to start from (resources/notices).
     */
    public function hasUsualText(): bool
    {
        return $this !== self::Other;
    }
}
