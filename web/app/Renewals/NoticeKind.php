<?php

namespace App\Renewals;

/**
 * The notices sent about a domain's expiry (P42), as stored in `domain_notices.kind`. Reminders before expiry are
 * `before_<days>`, one for each of `northname.renewals.reminder_days`.
 */
final class NoticeKind
{
    /** Automatic renewal was due, but account credit didn't cover it. */
    public const CREDIT_SHORT = 'credit_short';

    /** Automatic renewal placed and paid its order. Also what keeps it from renewing twice for one expiry date. */
    public const AUTO_RENEWED = 'auto_renewed';

    public const EXPIRED = 'expired';

    public const REDEMPTION = 'redemption';

    /** The last week in which the domain can still be renewed or restored. */
    public const LAST_CHANCE = 'last_chance';

    public const DELETED = 'deleted';

    /** Staff: the catalogue doesn't say how long the ending keeps an expired domain. */
    public const STAFF_PERIODS = 'staff_periods';

    /** Staff: automatic renewal was due, but the ending has no renewal price. */
    public const STAFF_NO_PRICE = 'staff_no_price';

    public static function before(int $days): string
    {
        return 'before_'.$days;
    }

    /**
     * The days of a `before_<days>` kind, or null for any other kind.
     */
    public static function daysOf(string $kind): ?int
    {
        return preg_match('/^before_(\d+)$/', $kind, $match) === 1 ? (int) $match[1] : null;
    }
}
