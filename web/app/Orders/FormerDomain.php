<?php

namespace App\Orders;

use App\Models\Domain;
use App\Support\Audit;
use App\Support\Localization\LocaleFormat;

/**
 * A name that was here before, in another account, and that somebody orders now (P66): it moved away or was deleted, or its
 * registration never came about. A name has one record, so the old one makes way. The account that had it keeps its orders,
 * invoices and the registry work done for it.
 */
final class FormerDomain
{
    /**
     * Not while it is with us, and not while its zone is still on our DNS: a person has to look at that first.
     */
    public static function canMakeWay(Domain $domain): bool
    {
        return in_array($domain->status, Domain::GONE, true) && ! $domain->dnsZone()->exists();
    }

    public static function makeWay(Domain $domain): void
    {
        Audit::record('domain.record_made_way', null, ['domain' => $domain->name, 'status' => $domain->status->value], $domain->account_id);
        $domain->delete();
    }

    /**
     * Why an account can't order the name because of what we know of it; null when nothing stands in the way.
     */
    public static function obstacle(string $name, int $accountId, bool $transfer): ?string
    {
        $domain = Domain::query()->where('name', $name)->first();
        $as = ['domain' => LocaleFormat::domain($name)];

        return match (true) {
            $domain === null => null,
            in_array($domain->status, Domain::GONE, true) => $domain->account_id === $accountId || self::canMakeWay($domain)
                ? null
                : __(':domain was with us before, in another account, and can’t be ordered online yet. Write to us, and we clear the way.', $as),
            $domain->account_id === $accountId => __(':domain is in this account already.', $as),
            $transfer => __(':domain is with us already, in another account. Its owner can move it to yours from their list of domains, without a code.', $as),
            default => __(':domain is no longer available.', $as),
        };
    }
}
