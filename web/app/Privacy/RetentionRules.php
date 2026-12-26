<?php

namespace App\Privacy;

use App\Privacy\Rules\AbuseReports;
use App\Privacy\Rules\ApiRecords;
use App\Privacy\Rules\Backups;
use App\Privacy\Rules\BillingRecords;
use App\Privacy\Rules\Carts;
use App\Privacy\Rules\ClosedAccounts;
use App\Privacy\Rules\CustomerNotices;
use App\Privacy\Rules\DomainRecords;
use App\Privacy\Rules\EmailRecords;
use App\Privacy\Rules\EndedWatches;
use App\Privacy\Rules\ForwardedMail;
use App\Privacy\Rules\IdentityData;
use App\Privacy\Rules\IpAddresses;
use App\Privacy\Rules\OrderEvidence;
use App\Privacy\Rules\SecurityLog;
use App\Privacy\Rules\SecurityRecords;
use App\Privacy\Rules\SettledInvitations;
use App\Privacy\Rules\SignInSessions;
use App\Privacy\Rules\SupportRequests;
use App\Privacy\Rules\TechnicalRecords;
use App\Privacy\Rules\UnusedHolders;
use App\Privacy\Rules\WebServerLog;
use App\Privacy\Rules\ZoneHistory;
use App\ServiceBox\ServiceBox;

/**
 * Every retention rule (P57), in the order the privacy policy lists them. A kind of personal data that isn't here has
 * no period, so a new table that holds someone's details needs a rule (and its line in RetentionTest).
 */
final class RetentionRules
{
    /** @var list<class-string<RetentionRule>> */
    public const RULES = [
        ClosedAccounts::class,
        SignInSessions::class,
        Carts::class,
        EndedWatches::class,
        SettledInvitations::class,
        IdentityData::class,
        UnusedHolders::class,
        IpAddresses::class,
        OrderEvidence::class,
        BillingRecords::class,
        EmailRecords::class,
        CustomerNotices::class,
        ForwardedMail::class,
        SecurityLog::class,
        SecurityRecords::class,
        AbuseReports::class,
        SupportRequests::class,
        DomainRecords::class,
        ZoneHistory::class,
        ApiRecords::class,
        WebServerLog::class,
        TechnicalRecords::class,
        Backups::class,
    ];

    /**
     * @return list<RetentionRule>
     */
    public static function all(): array
    {
        return array_map(fn (string $rule): RetentionRule => app($rule), self::RULES);
    }

    /**
     * Those the privacy policy lists: email forwarding only where there is a service box to do it (P62). Every rule is
     * applied all the same, so that nothing stays behind once there is none.
     *
     * @return list<RetentionRule>
     */
    public static function shown(): array
    {
        return array_values(array_filter(self::all(), fn (RetentionRule $rule): bool => ! $rule instanceof ForwardedMail || ServiceBox::inUse()));
    }
}
