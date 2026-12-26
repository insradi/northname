<?php

namespace App\Abuse;

use App\Enums\RegistryBackend as BackendName;
use App\Enums\RegistryOperationStatus;
use App\Enums\RegistryOperationType;
use App\Models\AbuseReport;
use App\Models\Domain;
use App\Models\RegistryOperation;
use App\Models\User;
use App\Notifications\DomainSuspensionChanged;
use App\Registry\BackendManager;
use App\Registry\HoldsDomains;
use App\Registry\Pipeline\OperationQueue;
use App\Support\Audit;

/**
 * Suspending a domain for abuse and lifting it again (P48). Where the registry lets Northname hold a domain
 * (App\Registry\HoldsDomains) it is a `set_hold` operation, and the domain counts as suspended once the registry has
 * done it. Elsewhere staff hold it in the registry's own panel and confirm it here. Either way the holder is told, and
 * both directions are audited.
 */
class DomainSuspensions
{
    public function __construct(
        private readonly BackendManager $backends,
        private readonly OperationQueue $operations,
        private readonly HolderNotices $holders,
    ) {}

    /**
     * Whether Northname can put the hold on at the registry by itself.
     */
    public function canHold(Domain $domain): bool
    {
        return $this->backends->for($this->backendOf($domain)) instanceof HoldsDomains;
    }

    /**
     * Suspends the report's domain. Returns the operation, or null when staff did it at the registry themselves.
     */
    public function suspend(AbuseReport $report, User $staff, bool $doneAtRegistry = false): ?RegistryOperation
    {
        $domain = app(AbuseReports::class)->domainOf($report);

        if ($domain->isSuspended()) {
            throw new AbuseProblem("{$domain->name} is suspended already.");
        }

        return $this->change($domain, true, $report, $staff, $doneAtRegistry);
    }

    /**
     * Lifts the suspension. Returns the operation, or null when staff did it at the registry themselves.
     */
    public function lift(Domain $domain, User $staff, bool $doneAtRegistry = false): ?RegistryOperation
    {
        if (! $domain->isSuspended()) {
            throw new AbuseProblem("{$domain->name} is not suspended.");
        }

        return $this->change($domain, false, $domain->suspensionReport()->first(), $staff, $doneAtRegistry);
    }

    /**
     * The hold is on, or off, at the registry: from OperationCompletion when a `set_hold` succeeds, or at once when
     * staff did it by hand.
     */
    public function applied(Domain $domain, bool $held, ?AbuseReport $report, ?User $staff = null, bool $byHand = false): void
    {
        $domain->update($held
            ? ['suspended_at' => now(), 'suspension_report_id' => $report?->id]
            : ['suspended_at' => null, 'suspension_report_id' => null]);

        Audit::record($held ? 'domain.suspended' : 'domain.suspension_lifted', $staff, array_filter([
            'domain' => $domain->name,
            'abuse_report' => $report?->uuid,
            'by_hand' => $byHand ?: null,
        ]), $domain->account_id);

        $this->holders->send($domain, new DomainSuspensionChanged($domain->name, $held));
    }

    /**
     * A hold, or its lifting, that is still on its way to the registry.
     */
    public function pending(Domain $domain): ?RegistryOperation
    {
        return RegistryOperation::query()
            ->where('domain_id', $domain->id)
            ->where('type', RegistryOperationType::SetHold->value)
            ->whereIn('status', array_map(fn (RegistryOperationStatus $status): string => $status->value, [
                RegistryOperationStatus::Queued, RegistryOperationStatus::Running, RegistryOperationStatus::Retrying,
                RegistryOperationStatus::Waiting, RegistryOperationStatus::NeedsHuman,
            ]))
            ->latest('id')
            ->first();
    }

    private function change(Domain $domain, bool $held, ?AbuseReport $report, User $staff, bool $doneAtRegistry): ?RegistryOperation
    {
        if ($this->pending($domain) !== null) {
            throw new AbuseProblem('A hold for this domain is on its way to the registry already.');
        }

        $automatic = $this->canHold($domain);

        if (! $automatic && ! $doneAtRegistry) {
            throw new AbuseProblem(($held ? 'Put ' : 'Take ').$domain->name.($held ? ' on hold' : ' off hold')
                .' in the registry’s own panel (or ask its abuse team) first, then confirm it here: Northname can’t do it through this registry’s API.');
        }

        Audit::record($held ? 'domain.suspension_requested' : 'domain.suspension_lift_requested', $staff, array_filter([
            'domain' => $domain->name,
            'abuse_report' => $report?->uuid,
            'by_hand' => $automatic ? null : true,
        ]), $domain->account_id);

        if (! $automatic) {
            $this->applied($domain, $held, $report, $staff, byHand: true);

            return null;
        }

        return $this->operations->queue($this->backendOf($domain), RegistryOperationType::SetHold, array_filter([
            'held' => $held,
            'report' => $report?->uuid,
        ], fn (mixed $value): bool => $value !== null), $domain);
    }

    private function backendOf(Domain $domain): BackendName
    {
        // Eloquent's value() casts, so this is usually the enum already.
        $backend = $domain->tld()->value('backend');

        return $backend instanceof BackendName ? $backend : BackendName::from((string) $backend);
    }
}
