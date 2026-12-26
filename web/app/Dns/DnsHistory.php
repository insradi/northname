<?php

namespace App\Dns;

use App\ClientArea\ClientAreaProblem;
use App\Dns\Records\RecordDraft;
use App\Dns\Records\RecordRules;
use App\Enums\DnsChangeKind;
use App\Enums\DnsRecordType;
use App\Forwarding\BoxRecords;
use App\Forwarding\ForwardDraft;
use App\Forwarding\WebForwards;
use App\MailForwarding\MailRecords;
use App\Models\DnsRecord;
use App\Models\DnsZone;
use App\Models\DnsZoneChange;
use App\Models\Domain;
use App\Models\User;
use App\Models\WebForward;
use App\Security\SecurityAlerts;
use App\Support\Audit;
use App\Support\Localization\LocaleFormat;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Support\Facades\DB;

/**
 * A zone's change history on Northname DNS (P64): every change with who made it, when, and the records it removed and
 * added. Any change can be undone while it is kept (`northname.dns.history_months`): what it added and is still there
 * goes, and what it removed comes back if it still fits. The undo is a change of its own, so it can be undone too.
 * Template applications (P63) are undone the same way. Web forwarding (P61) is kept beside the records, because one
 * takes the other's place.
 */
class DnsHistory
{
    public function __construct(private readonly DnsZones $zones) {}

    /**
     * Keeps a change. Called inside the transaction that made it.
     *
     * @param  list<RecordDraft>  $before  What the change removed
     * @param  list<RecordDraft>  $after  What it added
     * @param  array<string, string>  $details  Facts for the page, such as the template's service name
     * @param  list<ForwardDraft>  $forwardsBefore  The web forwarding it ended
     * @param  list<ForwardDraft>  $forwardsAfter  The web forwarding it started
     */
    public static function record(DnsZone $zone, ?User $user, DnsChangeKind $kind, array $before, array $after, array $details = [], ?DnsZoneChange $undoes = null, array $forwardsBefore = [], array $forwardsAfter = []): DnsZoneChange
    {
        $forwards = fn (array $drafts): ?array => $drafts === [] ? null : array_map(fn (ForwardDraft $forward): array => $forward->toArray(), $drafts);
        self::tellAboutMail($zone, $user, $kind, $before, $after);

        return DnsZoneChange::create([
            'dns_zone_id' => $zone->id,
            'user_id' => $user?->id,
            'kind' => $kind,
            'details' => $details === [] ? null : $details,
            'before' => array_map(fn (RecordDraft $record): array => $record->toArray(), $before),
            'after' => array_map(fn (RecordDraft $record): array => $record->toArray(), $after),
            'forwards_before' => $forwards($forwardsBefore),
            'forwards_after' => $forwards($forwardsAfter),
            'undoes_change_id' => $undoes?->id,
        ]);
    }

    /**
     * Links for new passwords arrive by email, so the owners hear when a domain's goes to servers it didn't go to before (P51). Not in
     * a new zone, which nothing leads to yet, and not for our own forwarding, which tells of each mailbox.
     *
     * @param  list<RecordDraft>  $before
     * @param  list<RecordDraft>  $after
     */
    private static function tellAboutMail(DnsZone $zone, ?User $user, DnsChangeKind $kind, array $before, array $after): void
    {
        $servers = fn (array $records): array => array_filter(array_map(
            fn (RecordDraft $record): string => $record->type === DnsRecordType::MX ? MailRecords::serverIn($record->content) : '',
            $records,
        ));
        $new = array_values(array_unique(array_diff($servers($after), $servers($before), [MailRecords::host()])));
        $domain = $new === [] || $kind === DnsChangeKind::ZoneCreated ? null : $zone->domain()->first();

        if ($domain !== null) {
            app(SecurityAlerts::class)->mailServersChanged($domain, $new, $user);
        }
    }

    /**
     * Undoes a change. Refused when it has been undone already, when nothing of it is left, or when a record it
     * removed no longer fits because of later changes; undoing those first works.
     *
     * @throws ClientAreaProblem
     */
    public function undo(DnsZoneChange $change, User $user): DnsZoneChange
    {
        $zone = $change->zone()->firstOrFail();
        $domain = ZoneAccess::zone($zone, $user);

        return DB::transaction(function () use ($zone, $domain, $change, $user): DnsZoneChange {
            $locked = DnsZone::query()->lockForUpdate()->findOrFail($zone->id);
            $current = DnsZoneChange::query()->lockForUpdate()->findOrFail($change->id);

            if ($current->isUndone()) {
                throw new ClientAreaProblem(__('That change has already been undone.'));
            }

            $records = $this->drafts($locked);
            $before = count($records);
            $remove = [];
            $restore = [];
            $stopped = $this->stopForwarding($domain, $current->afterForwards());
            $forwarded = BoxRecords::forwarded($locked);

            foreach ($current->afterRecords() as $added) {
                foreach ($records as $index => $record) {
                    if ($record->sameAs($added)) {
                        $remove[] = $record;
                        unset($records[$index]);

                        break;
                    }
                }
            }

            foreach ($current->beforeRecords() as $removed) {
                if (array_any($records, fn (RecordDraft $record): bool => $record->sameAs($removed))) {
                    continue;
                }

                self::orSayWhy(function () use ($records, $removed, $locked, $forwarded): void {
                    RecordRules::assertFits(array_values($records), $removed, $locked->name, $forwarded);
                });
                $records[] = $removed;
                $restore[] = $removed;
            }

            $started = $this->startForwarding($domain, $current->beforeForwards(), array_values($records));

            if ($remove === [] && $restore === [] && $stopped === [] && $started === []) {
                throw new ClientAreaProblem(__('There is nothing left to undo: the zone is already as it was before that change.'));
            }

            if (count($records) > $before) {
                RecordRules::assertRoom(count($records));
            }

            $this->write($locked, $remove, $restore);
            $template = $current->kind === DnsChangeKind::TemplateApplied;
            $details = is_array($current->details) ? $current->details : [];
            $undo = self::record(
                $locked,
                $user,
                $template ? DnsChangeKind::TemplateUndone : DnsChangeKind::ChangeUndone,
                $remove,
                $restore,
                array_filter(['service' => $details['service'] ?? null], is_string(...)),
                $current,
                $stopped,
                $started,
            );

            $current->update(['undone_by_change_id' => $undo->id]);
            $current->application()->first()?->update(['undone_at' => now(), 'undone_by' => $user->id]);
            $this->zones->changed($locked);

            Audit::record($template ? 'dns.template_undone' : 'dns.change_undone', $user, [
                'domain' => $locked->name,
                'change' => (string) $current->getAttribute('uuid'),
                'removed' => count($remove),
                'restored' => count($restore),
                ...array_filter([
                    'forwarding_stopped' => implode(', ', array_map(fn (ForwardDraft $forward): string => $forward->name, $stopped)),
                    'forwarding_started' => implode(', ', array_map(fn (ForwardDraft $forward): string => $forward->name, $started)),
                ]),
            ], $locked->account_id);

            return $undo;
        });
    }

    /**
     * Takes records out of the zone and puts others in, as one change. Records of one name and type end up with one
     * TTL, the last one given.
     *
     * @param  list<RecordDraft>  $remove
     * @param  list<RecordDraft>  $add
     */
    public function write(DnsZone $zone, array $remove, array $add): void
    {
        foreach ($remove as $draft) {
            // Compared here rather than in SQL: the database compares text without regard to case.
            $zone->records()->where('name', $draft->name)->where('type', $draft->type->value)->orderBy('id')->get()
                ->first(fn (DnsRecord $record): bool => $record->content === $draft->content)
                ?->delete();
        }

        foreach ($add as $draft) {
            $zone->records()->create(['name' => $draft->name, 'type' => $draft->type, 'ttl' => $draft->ttl, 'content' => $draft->content]);
            $this->zones->shareTtl($zone, $draft);
        }
    }

    /**
     * Forgets changes older than the history keeps.
     *
     * @return int How many were removed
     */
    public function prune(?CarbonInterface $now = null): int
    {
        return DnsZoneChange::query()->where('created_at', '<', ($now ?? now())->copy()->subMonths(config()->integer('northname.dns.history_months')))->delete();
    }

    /**
     * Stops the web forwarding a change started, where it is still as the change left it.
     *
     * @param  list<ForwardDraft>  $drafts
     * @return list<ForwardDraft> What was stopped
     */
    private function stopForwarding(Domain $domain, array $drafts): array
    {
        $stopped = [];

        foreach ($drafts as $draft) {
            $forward = $this->forward($domain, $draft->name);

            if ($forward !== null && ForwardDraft::fromForward($forward)->sameAs($draft)) {
                $forward->delete();
                $stopped[] = $draft;
            }
        }

        return $stopped;
    }

    /**
     * Brings back the web forwarding a change ended.
     *
     * @param  list<ForwardDraft>  $drafts
     * @param  list<RecordDraft>  $records  The zone as the undo leaves it
     * @return list<ForwardDraft> What was brought back
     *
     * @throws ClientAreaProblem
     */
    private function startForwarding(Domain $domain, array $drafts, array $records): array
    {
        $started = [];

        foreach ($drafts as $draft) {
            $now = $this->forward($domain, $draft->name);

            if ($now !== null && ForwardDraft::fromForward($now)->sameAs($draft)) {
                continue;
            }

            if (! WebForwards::offered()) {
                throw new ClientAreaProblem(__('Web forwarding isn’t available right now.'));
            }

            self::orSayWhy(function () use ($domain, $draft, $records, $now): void {
                if ($now !== null) {
                    throw new ClientAreaProblem(__('The visitors of :name are sent to another address. Switch web forwarding off for it first.', [
                        'name' => LocaleFormat::domain($now->host),
                    ]));
                }

                WebForwards::put($domain, $draft, $records);
            });
            $started[] = $draft;
        }

        return $started;
    }

    private function forward(Domain $domain, string $name): ?WebForward
    {
        return WebForward::query()->where('domain_id', $domain->id)->where('name', $name)->first();
    }

    /**
     * What stands in the way of an undo, said as such.
     *
     * @throws ClientAreaProblem
     */
    private static function orSayWhy(Closure $step): void
    {
        try {
            $step();
        } catch (ClientAreaProblem $problem) {
            throw new ClientAreaProblem(__('This can’t be undone any more, because the zone has changed since: :reason Undo the later changes first, or change the records by hand.', [
                'reason' => $problem->getMessage(),
            ]));
        }
    }

    /**
     * @return list<RecordDraft>
     */
    private function drafts(DnsZone $zone): array
    {
        return array_values($zone->records()->orderBy('id')->get()->map(fn (DnsRecord $record): RecordDraft => RecordDraft::fromRecord($record))->all());
    }
}
