<?php

namespace App\Renewals;

use App\ClientArea\DomainRenewals;
use App\Enums\DomainStatus;
use App\Models\Domain;
use App\Support\Audit;
use Illuminate\Database\Eloquent\Collection;

/**
 * Moves domains along their expiry calendar (P42, ExpiryDates): active → expired on the expiry date, then → in
 * redemption and → deleted as the ending's grace and redemption periods run out. Only ever forward; a renewal or a
 * restore that goes through brings a domain back (OperationCompletion).
 *
 * The calendar is Northname's record, not a question to the registry: a domain renewed at the registry some other way
 * is P43's reconciliation to find. Two cautions keep the dates from doing harm:
 *
 * - an ending whose periods the catalogue doesn't know leaves its domains "expired", and staff are asked once to fill
 *   in the periods, rather than the customer being told a guess;
 * - a domain with a paid renewal or restore still on its way is never marked deleted.
 */
class ExpiryWatch
{
    /** The order statuses move in. */
    private const STAGES = [
        DomainStatus::Active->value => 0,
        DomainStatus::Expired->value => 1,
        DomainStatus::Redemption->value => 2,
        DomainStatus::Deleted->value => 3,
    ];

    public function __construct(
        private readonly DomainRenewals $renewals,
        private readonly RenewalNotices $notices,
    ) {}

    /**
     * @return array{expired: int, redemption: int, deleted: int}
     */
    public function run(): array
    {
        $moved = ['expired' => 0, 'redemption' => 0, 'deleted' => 0];

        Domain::query()
            ->whereIn('status', [DomainStatus::Active->value, DomainStatus::Expired->value, DomainStatus::Redemption->value])
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', now())
            ->chunkById(200, function (Collection $domains) use (&$moved): void {
                foreach ($domains as $domain) {
                    $status = $this->advance($domain);

                    if ($status === DomainStatus::Expired) {
                        $moved['expired']++;
                    } elseif ($status === DomainStatus::Redemption) {
                        $moved['redemption']++;
                    } elseif ($status === DomainStatus::Deleted) {
                        $moved['deleted']++;
                    }
                }
            });

        return $moved;
    }

    /**
     * Moves one domain to where its calendar says it is. Returns the new status, or null when it stays.
     */
    public function advance(Domain $domain): ?DomainStatus
    {
        $dates = ExpiryDates::for($domain);

        if ($dates === null) {
            return null;
        }

        $target = $dates->statusAt(now());

        if (! $dates->knowsPeriods() && $target === DomainStatus::Expired) {
            $tld = $domain->tld()->first();
            $this->notices->tellStaff(
                $domain,
                NoticeKind::STAFF_PERIODS,
                $dates,
                'An expired domain\'s ending has no grace or redemption period',
                sprintf('%s expired on %s. The catalogue doesn\'t say how long .%s keeps an expired domain, so it stays "expired" here. Fill in the grace and redemption periods in Admin → Catalogue → Endings.', $domain->name, $dates->expiresAt->toDateString(), $tld->name ?? '?'),
            );
        }

        if ((self::STAGES[$target->value] ?? 0) <= (self::STAGES[$domain->status->value] ?? 0)) {
            return null;
        }

        if ($target === DomainStatus::Deleted && $this->renewals->underway($domain)) {
            return null;
        }

        $before = $domain->status;
        $domain->update(['status' => $target]);

        Audit::record('domain.'.$target->value, null, [
            'domain' => $domain->name,
            'from' => $before->value,
            'expired_on' => $dates->expiresAt->toDateString(),
        ], $domain->account_id);

        return $target;
    }
}
