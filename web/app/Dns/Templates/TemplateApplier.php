<?php

namespace App\Dns\Templates;

use App\ClientArea\ClientAreaProblem;
use App\Dns\DnsHistory;
use App\Dns\DnsHosting;
use App\Dns\DnsZones;
use App\Dns\Records\RecordDraft;
use App\Enums\ApiErrorCode;
use App\Enums\DnsChangeKind;
use App\Forwarding\BoxRecords;
use App\Models\DnsRecord;
use App\Models\DnsTemplateApplication;
use App\Models\DnsZone;
use App\Models\User;
use App\Support\Audit;
use Illuminate\Support\Facades\DB;

/**
 * Applies templates to zones on Northname DNS (P63), and undoes them. The plan is worked out again under the zone's
 * lock, so what is applied is what the zone holds at that moment; when that differs from what the customer was shown,
 * they are asked to look again. The same people who may edit the zone's records may apply templates (DnsHosting).
 * Each application is a change in the zone's history (P64), which is also how it is undone.
 */
class TemplateApplier
{
    public function __construct(
        private readonly DnsHosting $hosting,
        private readonly DnsZones $zones,
        private readonly DnsHistory $history,
        private readonly TemplatePlanner $planner,
    ) {}

    /**
     * What applying the template to the zone would change now.
     *
     * @param  array<string, string>  $values
     * @param  list<string>|null  $groups
     *
     * @throws ClientAreaProblem
     */
    public function plan(DnsZone $zone, Template $template, string $host, array $values, ?array $groups = null): TemplatePlan
    {
        return $this->planner->plan($template, $zone->name, $this->drafts($zone), $host, $values, $groups, BoxRecords::forwarded($zone));
    }

    /**
     * @param  array<string, string>  $values
     * @param  list<string>|null  $groups  Domain Connect group IDs; null for every record
     * @param  string|null  $shown  The fingerprint of the plan the customer agreed to
     *
     * @throws ClientAreaProblem
     */
    public function apply(DnsZone $zone, User $user, Template $template, string $host, array $values, ?array $groups = null, ?string $shown = null): DnsTemplateApplication
    {
        $this->hosting->guardZone($zone, $user);

        return DB::transaction(function () use ($zone, $user, $template, $host, $values, $groups, $shown): DnsTemplateApplication {
            $locked = DnsZone::query()->lockForUpdate()->findOrFail($zone->id);
            $plan = $this->plan($locked, $template, $host, $values, $groups);

            if ($shown !== null && ! hash_equals($plan->fingerprint(), $shown)) {
                throw new TemplateProblem(__('The zone changed after these changes were shown. Check them again, then apply.'), reason: ApiErrorCode::ZoneChanged);
            }

            if ($plan->isEmpty()) {
                throw new TemplateProblem(__('The zone already has every record this template adds.'), reason: ApiErrorCode::NothingToChange);
            }

            $this->history->write($locked, $plan->removes, $plan->adds);
            $change = DnsHistory::record($locked, $user, DnsChangeKind::TemplateApplied, $plan->removes, $plan->adds, array_filter([
                'service' => $template->serviceName,
                'source' => $template->source,
                'host' => $plan->host,
            ], fn (string $value): bool => $value !== ''));

            $application = DnsTemplateApplication::create([
                'dns_zone_id' => $locked->id,
                'dns_zone_change_id' => $change->id,
                'user_id' => $user->id,
                'source' => $template->source,
                'provider_id' => $template->providerId,
                'service_id' => $template->serviceId,
                'service_name' => $template->serviceName,
                'host' => $plan->host,
                'variables' => $plan->values,
                'added' => array_map(fn (RecordDraft $record): array => $record->toArray(), $plan->adds),
                'removed' => array_map(fn (RecordDraft $record): array => $record->toArray(), $plan->removes),
            ]);

            $this->zones->changed($locked);
            Audit::record('dns.template_applied', $user, [
                'domain' => $locked->name,
                'template' => $template->key(),
                'version' => $template->version,
                'host' => $plan->host,
                'added' => count($plan->adds),
                'removed' => count($plan->removes),
            ], $locked->account_id);

            return $application;
        });
    }

    /**
     * Takes the application's records out again and puts back the ones it removed, through the zone's history
     * (DnsHistory::undo): a record the customer has since removed stays removed, and one that no longer fits (a later
     * template replaced it, say) makes the undo refused; undoing the later change first works.
     *
     * @throws ClientAreaProblem
     */
    public function undo(DnsTemplateApplication $application, User $user): void
    {
        $change = $application->change()->first();

        if ($change === null) {
            throw new ClientAreaProblem(__('That change is older than the history keeps, so it can’t be undone here any more.'));
        }

        $this->history->undo($change, $user);
    }

    /**
     * @return list<RecordDraft>
     */
    private function drafts(DnsZone $zone): array
    {
        return array_values($zone->records()->orderBy('id')->get()->map(fn (DnsRecord $record): RecordDraft => RecordDraft::fromRecord($record))->all());
    }
}
