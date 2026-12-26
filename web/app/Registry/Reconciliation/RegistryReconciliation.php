<?php

namespace App\Registry\Reconciliation;

use App\Enums\DomainStatus;
use App\Enums\DriftField;
use App\Enums\DriftStatus;
use App\Enums\RegistryBackend as BackendName;
use App\Enums\RegistryCheckStatus;
use App\Jobs\ReconcileRegistry;
use App\Models\Domain;
use App\Models\RegistryCheck;
use App\Models\RegistryDrift;
use App\Models\User;
use App\Registry\BackendManager;
use App\Registry\Data\DomainSnapshot;
use App\Registry\RegistryError;
use App\Security\SecurityAlerts;
use App\Settings\MissingSettingException;
use Filament\Notifications\Notification;
use Illuminate\Support\Str;

/**
 * Reconciliation with the registries (P43): what each registry says about Northname's domains, against Northname's
 * own record. It only reads. Every difference becomes a RegistryDrift for staff, who accept the registry's value or
 * dismiss it (RegistryDrifts); a difference that goes away by itself is resolved at the next check.
 *
 * - **Nightly** (`registry:reconcile`, 01:30): every registry with domains here, and Dynadot and OVH even without,
 *   because they list their whole account and so show a domain Northname doesn't know.
 * - **When Traficom's poll queue names a domain** (App\Registry\Node\PollMessages), and when staff ask: that domain.
 *
 * A run is a chain of queue jobs (ReconcileRegistry), each asking the registry for as long as the budget allows. Only
 * a registry's "not in our account" makes a domain missing: a domain it couldn't answer for is counted as unreadable,
 * and a registry that can't be asked at all fails the run. Never the alarming guess.
 */
class RegistryReconciliation
{
    /** Domains Northname holds at a registry. The others are on their way in, or gone. */
    public const HELD = [DomainStatus::Active, DomainStatus::Expired, DomainStatus::Redemption];

    /** Gone for good here, so the registry shouldn't have them any more. */
    public const GONE = Domain::GONE;

    public function __construct(
        private readonly BackendManager $backends,
        private readonly DriftDetector $detector,
        private readonly SecurityAlerts $alerts,
    ) {}

    /**
     * Starts a check of every registry with something to check.
     *
     * @return list<RegistryCheck>
     */
    public function start(string $source = RegistryCheck::NIGHTLY, ?BackendName $only = null): array
    {
        $checks = [];
        $listing = (array) config('northname.reconciliation.list_accounts');

        foreach (BackendName::cases() as $backend) {
            if ($only !== null && $backend !== $only) {
                continue;
            }

            $names = $this->heldNames($backend);

            if ($names === [] && ! in_array($backend->value, $listing, true)) {
                continue;
            }

            $check = $this->startCheck($backend, $source, count($names));
            ReconcileRegistry::dispatch($check->id, $names, true);
            $checks[] = $check;
        }

        return $checks;
    }

    /**
     * Checks one domain: a Traficom poll message named it, or staff asked. Queued, or with $now right away (the
     * command line prints the answer).
     */
    public function checkDomain(Domain $domain, string $source, bool $now = false): RegistryCheck
    {
        $check = $this->startCheck($domain->tld()->firstOrFail()->backend, $source, 1);

        if ($now) {
            ReconcileRegistry::dispatchSync($check->id, [$domain->name], false);
        } else {
            ReconcileRegistry::dispatch($check->id, [$domain->name], false);
        }

        return $check;
    }

    /**
     * One job's worth (ReconcileRegistry): asks the registry about these names and records what differs.
     *
     * @param  list<string>  $names
     * @param  bool  $wholeAccount  Also compare the registry's whole account with Northname, when it can list it
     * @return list<string> The names the time ran out for
     */
    public function process(RegistryCheck $check, array $names, bool $wholeAccount): array
    {
        $deadline = microtime(true) + config()->integer('northname.reconciliation.budget_seconds');

        // A registry that isn't set up yet is skipped quietly; its message says which setting is missing.
        try {
            $snapshot = $this->backends->for($check->backend)->snapshot($names, $deadline);
        } catch (MissingSettingException $exception) {
            $this->finish($check, RegistryCheckStatus::Skipped, $exception->getMessage());

            return [];
        } catch (RegistryError $error) {
            $this->finish($check, $error->errorCode === RegistryError::MISSING_SETTING ? RegistryCheckStatus::Skipped : RegistryCheckStatus::Failed, $error->getMessage());

            return [];
        }

        $new = 0;
        $domains = Domain::query()->whereIn('name', $names)->get()->keyBy('name');

        foreach ($snapshot->found as $name => $found) {
            $domain = $domains->get($name);

            if ($domain instanceof Domain) {
                $new += $this->compare($check, $domain, $found);
            }
        }

        foreach ($snapshot->missing as $name) {
            $domain = $domains->get($name);

            if ($domain instanceof Domain && in_array($domain->status, self::HELD, true)
                && $this->record($check, $domain, $name, DriftField::Missing, $domain->status->value, null, $snapshot->notes[$name] ?? null)) {
                $new++;
            }
        }

        if ($wholeAccount && $snapshot->account !== null) {
            $new += $this->account($check, $snapshot->account);
        }

        $unreadable = array_map(fn (string $name, string $why): string => "{$name} ({$why})", array_keys($snapshot->unreadable), $snapshot->unreadable);

        $check->update([
            'checked' => $check->checked + count($snapshot->found) + count($snapshot->missing),
            'unreadable' => $check->unreadable + count($snapshot->unreadable),
            'differences' => $check->differences + $new,
            'message' => $unreadable === [] ? $check->message : Str::limit('Could not read: '.implode('; ', $unreadable), 1000),
        ]);

        return $snapshot->unreached;
    }

    /**
     * Ends a run, and tells staff what it found or why it couldn't look.
     */
    public function finish(RegistryCheck $check, RegistryCheckStatus $status = RegistryCheckStatus::Done, ?string $message = null): void
    {
        $check->update([
            'status' => $status,
            'message' => $message ?? $check->message,
            'finished_at' => now(),
        ]);

        $staff = User::query()->where('is_staff', true)->get();

        if ($staff->isEmpty() || $status === RegistryCheckStatus::Skipped) {
            return;
        }

        $registry = self::registryName($check->backend);

        if ($status === RegistryCheckStatus::Failed) {
            Notification::make()->danger()
                ->title("Couldn't check {$registry}")
                ->body(Str::limit((string) $check->message, 300).' Nothing was marked missing or changed.')
                ->sendToDatabase($staff);

            return;
        }

        if ($check->differences > 0) {
            Notification::make()->warning()
                ->title("{$registry}: {$check->differences} new difference(s) with Northname's records")
                ->body('See Registry → Registry drift, where each one can be accepted or dismissed.')
                ->sendToDatabase($staff);
        }
    }

    public static function registryName(BackendName $backend): string
    {
        return match ($backend) {
            BackendName::FiEpp => 'Traficom',
            BackendName::AxManual => 'the .ax registry',
            BackendName::Dynadot => 'Dynadot',
            BackendName::Ovh => 'OVH',
        };
    }

    /**
     * Records the differences for one domain the registry answered for, and resolves the ones that are gone.
     */
    private function compare(RegistryCheck $check, Domain $domain, DomainSnapshot $found): int
    {
        $differences = [];

        foreach ($this->detector->compare($domain, $found, now()) as $difference) {
            $differences[$difference->field->value] = $difference;
        }

        $new = 0;

        // The registry has it, so it isn't missing; and every field it reported is settled one way or the other.
        foreach ([DriftField::Missing, ...$found->fields] as $field) {
            $difference = $differences[$field->value] ?? null;

            if ($difference === null) {
                $this->resolve($check->backend, $domain->name, $field);
            } elseif ($this->record($check, $domain, $domain->name, $field, $difference->ours, $difference->theirs)) {
                $new++;
            }
        }

        // Whether the holder is hidden is learned here when nobody knew it (P67): that isn't a difference.
        $domain->forceFill(['last_synced_at' => now(), 'whois_privacy' => $domain->whois_privacy ?? $found->info->hidden])->saveQuietly();

        return $new;
    }

    /**
     * The registry's whole account against Northname: names it has that Northname doesn't know, and domains Northname
     * thinks are gone that it still has.
     *
     * @param  list<string>  $account
     */
    private function account(RegistryCheck $check, array $account): int
    {
        $new = 0;
        $known = Domain::query()->whereIn('name', $account)->get()->keyBy('name');

        foreach ($account as $name) {
            $domain = $known->get($name);

            if (! $domain instanceof Domain) {
                $new += $this->record($check, null, $name, DriftField::Unknown, null, DomainStatus::Active->value) ? 1 : 0;

                continue;
            }

            $this->resolve($check->backend, $name, DriftField::Unknown);

            if (in_array($domain->status, self::GONE, true)
                && $this->record($check, $domain, $name, DriftField::Status, $domain->status->value, DomainStatus::Active->value)) {
                $new++;
            }
        }

        // Names that have left the account since: an unknown one is no longer there, and a domain gone here is gone
        // there too.
        $inAccount = array_flip($account);
        $leftovers = RegistryDrift::query()
            ->with('domain')
            ->where('backend', $check->backend->value)
            ->whereIn('field', [DriftField::Unknown->value, DriftField::Status->value])
            ->whereIn('status', [DriftStatus::Open->value, DriftStatus::Dismissed->value])
            ->get();

        foreach ($leftovers as $drift) {
            $gone = $drift->field === DriftField::Unknown || ($drift->domain !== null && in_array($drift->domain->status, self::GONE, true));

            if ($gone && ! isset($inAccount[$drift->domain_name])) {
                $this->settle($drift);
            }
        }

        return $new;
    }

    /**
     * Opens a drift, or updates the one already open with the latest values. A difference staff dismissed stays
     * dismissed while it doesn't change; a changed one, or one that went away and came back, is new.
     *
     * @return bool Whether the difference is new
     */
    private function record(RegistryCheck $check, ?Domain $domain, string $name, DriftField $field, mixed $ours, mixed $theirs, ?string $detail = null): bool
    {
        $detail = $detail === null ? null : Str::limit($detail, 490);
        $latest = RegistryDrift::query()
            ->where('backend', $check->backend->value)
            ->where('domain_name', $name)
            ->where('field', $field->value)
            ->whereIn('status', [DriftStatus::Open->value, DriftStatus::Dismissed->value])
            ->latest('id')
            ->first();

        if ($latest !== null && $latest->isOpen()) {
            $latest->update([
                'domain_id' => $domain->id ?? $latest->getAttribute('domain_id'),
                'ours' => $ours,
                'theirs' => $theirs,
                'detail' => $detail ?? $latest->detail,
                'last_seen_at' => now(),
            ]);

            return false;
        }

        if ($latest !== null && json_encode($latest->getAttribute('ours')) === json_encode($ours) && json_encode($latest->getAttribute('theirs')) === json_encode($theirs)) {
            $latest->update(['last_seen_at' => now()]);

            return false;
        }

        RegistryDrift::create([
            'backend' => $check->backend,
            'domain_id' => $domain?->id,
            'domain_name' => $name,
            'field' => $field,
            'ours' => $ours,
            'theirs' => $theirs,
            'status' => DriftStatus::Open,
            'detail' => $detail,
            'registry_check_id' => $check->id,
            'detected_at' => now(),
            'last_seen_at' => now(),
        ]);

        // Other nameservers at the registry than Northname knew: the owners hear at once (P49), before staff look,
        // because that is what a hijacked domain looks like.
        if ($field === DriftField::Nameservers && $domain !== null && DriftDetector::hostnames($ours) !== []) {
            $this->alerts->nameserversChanged($domain, DriftDetector::hostnames($ours), DriftDetector::hostnames($theirs), 'registry');
        }

        return true;
    }

    /**
     * The registry and Northname agree on this again. An open difference is resolved, and so is one staff dismissed,
     * so that it is raised again if it comes back (a registry's own renewal switched on again, say).
     */
    private function resolve(BackendName $backend, string $name, DriftField $field): void
    {
        $drifts = RegistryDrift::query()
            ->where('backend', $backend->value)
            ->where('domain_name', $name)
            ->where('field', $field->value)
            ->whereIn('status', [DriftStatus::Open->value, DriftStatus::Dismissed->value])
            ->get();

        foreach ($drifts as $drift) {
            $this->settle($drift);
        }
    }

    /**
     * Marks a difference resolved; one staff dismissed keeps its note and the time it was closed.
     */
    private function settle(RegistryDrift $drift): void
    {
        $drift->update(['status' => DriftStatus::Resolved, 'closed_at' => $drift->getAttribute('closed_at') ?? now()]);
    }

    private function startCheck(BackendName $backend, string $source, int $domains): RegistryCheck
    {
        return RegistryCheck::create([
            'backend' => $backend,
            'source' => $source,
            'status' => RegistryCheckStatus::Running,
            'domains' => $domains,
            'started_at' => now(),
        ]);
    }

    /**
     * @return list<string>
     */
    private function heldNames(BackendName $backend): array
    {
        $names = [];

        foreach (Domain::query()
            ->whereIn('status', array_map(fn (DomainStatus $status): string => $status->value, self::HELD))
            ->whereHas('tld', fn ($query) => $query->where('backend', $backend->value))
            ->orderBy('name')
            ->pluck('name') as $name) {
            if (is_string($name) && $name !== '') {
                $names[] = $name;
            }
        }

        return $names;
    }
}
