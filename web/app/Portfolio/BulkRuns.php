<?php

namespace App\Portfolio;

use App\ClientArea\ClientAreaProblem;
use App\ClientArea\DomainActions;
use App\ClientArea\NameserverInput;
use App\Dns\DnsZones;
use App\Dns\Templates\Template;
use App\Dns\Templates\TemplateApplier;
use App\Dns\Templates\TemplateLibrary;
use App\Dns\Templates\TemplatePlan;
use App\Dns\Templates\TemplateProblem;
use App\Enums\BulkAction;
use App\Enums\BulkRunStatus;
use App\Enums\DelayedChangeKind;
use App\Enums\DnsZoneStatus;
use App\Enums\DomainStatus;
use App\Enums\RegistryBackend;
use App\Jobs\WorkThroughBulkRun;
use App\Models\Account;
use App\Models\BulkRun;
use App\Models\BulkRunItem;
use App\Models\DnsZone;
use App\Models\Domain;
use App\Models\RegistryOperation;
use App\Models\User;
use App\Security\ChangeDelay;
use App\Security\SecurityAlerts;
use App\Security\SecurityProblem;
use App\Support\Audit;
use App\Support\Localization\LocaleFormat;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Support\Traits\Localizable;
use LogicException;

/**
 * One thing done to many domains (P66). The customer chooses domains in their list (a draft), says what is to be done, and
 * a queued job goes through them one by one with the same actions a single domain's page uses, so the same rules hold.
 * What can't be done to one domain is written beside it and stops none of the others.
 *
 * Renewing several is one order (App\ClientArea\DomainRenewals), and giving several away is one move (DomainMoves): for
 * those a run only holds the choice.
 */
class BulkRuns
{
    use Localizable;

    public function __construct(
        private readonly DomainActions $actions,
        private readonly ChangeDelay $delay,
        private readonly SecurityAlerts $alerts,
        private readonly TemplateLibrary $templates,
        private readonly TemplateApplier $applier,
    ) {}

    public static function most(): int
    {
        return config()->integer('northname.portfolio.bulk_most');
    }

    /**
     * @param  Collection<int, Domain>  $domains
     *
     * @throws ClientAreaProblem
     */
    public function choose(Account $account, User $user, BulkAction $action, Collection $domains): BulkRun
    {
        $this->guardRole($account, $user, $action);

        if ($domains->isEmpty()) {
            throw new ClientAreaProblem(__('Choose at least one domain.'));
        }

        if ($domains->count() > self::most()) {
            throw new ClientAreaProblem(__('Choose at most :count domains at a time.', ['count' => self::most()]));
        }

        return DB::transaction(function () use ($account, $user, $action, $domains): BulkRun {
            $run = BulkRun::create(['account_id' => $account->id, 'user_id' => $user->id, 'action' => $action, 'status' => BulkRunStatus::Draft]);

            foreach ($domains as $domain) {
                $run->items()->create(['domain_id' => $domain->id, 'domain_name' => $domain->name]);
            }

            return $run;
        });
    }

    /**
     * The customer has said what is to be done.
     *
     * @param  array<string, mixed>  $details
     *
     * @throws ClientAreaProblem
     * @throws SecurityProblem
     */
    public function start(BulkRun $run, User $user, array $details = []): void
    {
        $account = $run->account()->firstOrFail();
        $this->guardRole($account, $user, $run->action);

        DB::transaction(function () use ($run, $account, $user, $details): void {
            $locked = BulkRun::query()->lockForUpdate()->findOrFail($run->id);

            if ($locked->status !== BulkRunStatus::Draft) {
                throw new ClientAreaProblem(__('This has been started already.'));
            }

            $locked->update(['user_id' => $user->id, 'details' => $details === [] ? null : $details]);
            Audit::record('domains.bulk_requested', $user, ['run' => $locked->uuid, 'action' => $locked->action->value, 'domains' => $locked->items()->count()], $account->id);

            if ($locked->action->isSensitive() && $this->delay->applies($account)) {
                $locked->update(['status' => BulkRunStatus::Held]);
                $this->delay->hold($account, null, $user, DelayedChangeKind::Bulk, ['bulk' => $locked->uuid]);

                return;
            }

            $this->begin($locked);
        });

        $run->refresh();
    }

    /**
     * What it was for has been done in another way: an order, or a move.
     *
     * @param  array<string, mixed>  $details  Where that is
     */
    public function finish(BulkRun $run, array $details): void
    {
        $run->update(['status' => BulkRunStatus::Finished, 'details' => $details, 'started_at' => now(), 'finished_at' => now()]);
        $run->items()->whereNull('problem')->update(['done_at' => now()]);
    }

    /**
     * The owners' waiting time is over, or they have all said yes (App\Security\ChangeDelay).
     *
     * @throws SecurityProblem
     */
    public function release(string $uuid): void
    {
        $run = BulkRun::query()->where('uuid', $uuid)->where('status', BulkRunStatus::Held->value)->first();

        if ($run === null) {
            throw new SecurityProblem(__('This change is no longer waiting.'));
        }

        $this->begin($run);
    }

    /**
     * The owners cancelled it while it waited for them.
     */
    public function drop(string $uuid): void
    {
        BulkRun::query()->where('uuid', $uuid)->where('status', BulkRunStatus::Held->value)
            ->update(['status' => BulkRunStatus::Cancelled->value, 'finished_at' => now()]);
    }

    /**
     * Goes on with the run until it is through or $deadline has passed; true when nothing is left.
     *
     * @param  float  $deadline  microtime(true)
     */
    public function work(BulkRun $run, float $deadline): bool
    {
        if ($run->status !== BulkRunStatus::Running) {
            return true;
        }

        $user = $run->user()->first();

        return $this->withLocale($user?->preferredLocale() ?? config()->string('app.locale'), function () use ($run, $user, $deadline): bool {
            foreach ($run->items()->whereNull('done_at')->whereNull('problem')->whereNull('registry_operation_id')->with('domain.tld')->get() as $item) {
                if (microtime(true) >= $deadline) {
                    return false;
                }

                $this->take($run, $item, $user);
            }

            $run->update(['status' => BulkRunStatus::Finished, 'finished_at' => now()]);

            return true;
        });
    }

    /**
     * What applying a template would change in each domain's zone, before anything does: a plan, or why there is none.
     *
     * @param  array<string, string>  $values
     * @return array<string, TemplatePlan|string> By domain name
     *
     * @throws TemplateProblem When the template or a value can't be used at all
     */
    public function preview(BulkRun $run, Template $template, string $host, array $values): array
    {
        $plans = [];
        $planned = false;
        $refusal = null;

        foreach ($run->items()->with('domain')->get() as $item) {
            try {
                $plan = $this->applier->plan($this->zone($item->domain, $item->domain_name), $template, $host, $values);
                $plans[$item->domain_name] = $plan->isEmpty() ? __('The zone already has every record this template adds.') : $plan;
                $planned = true;
            } catch (TemplateProblem $problem) {
                $refusal ??= $problem;
                $plans[$item->domain_name] = $problem->getMessage();
            } catch (ClientAreaProblem $problem) {
                $plans[$item->domain_name] = $problem->getMessage();
            }
        }

        // The same mistake in every one of them is a mistake in the form.
        if (! $planned && $refusal !== null) {
            throw $refusal;
        }

        return $plans;
    }

    private function begin(BulkRun $run): void
    {
        $run->update(['status' => BulkRunStatus::Running, 'started_at' => now()]);
        $user = $run->user()->first();
        $details = $run->details ?? [];

        // One alert for all of them; each on its own would say no more, and bury the rest of the owners' mail.
        if ($run->action === BulkAction::Nameservers) {
            $hosts = is_array($details['nameservers'] ?? null) ? array_values(array_filter($details['nameservers'], is_string(...))) : [];
            $names = array_values($run->items()->pluck('domain_name')->map(fn (mixed $name): string => (string) $name)->all());
            $this->alerts->manyNameserversChanged($run->account()->firstOrFail(), $names, $hosts, $user);
        }

        WorkThroughBulkRun::dispatch($run->id)->afterCommit();
    }

    private function take(BulkRun $run, BulkRunItem $item, ?User $user): void
    {
        $domain = $item->domain;

        try {
            if ($user === null || $domain === null || $domain->account_id !== (int) $run->getAttribute('account_id')) {
                throw new ClientAreaProblem(__('The domain is no longer in this account.'));
            }

            $operation = $this->act($run, $domain, $user);
            $item->update($operation === null ? ['done_at' => now()] : ['registry_operation_id' => $operation->id]);
        } catch (ClientAreaProblem|SecurityProblem|LogicException $problem) {
            $item->update(['problem' => Str::limit($problem->getMessage(), 490)]);
        }
    }

    /**
     * The registry's part of it, or null when it is done.
     *
     * @throws ClientAreaProblem
     * @throws SecurityProblem
     */
    private function act(BulkRun $run, Domain $domain, User $user): ?RegistryOperation
    {
        $details = $run->details ?? [];

        switch ($run->action) {
            case BulkAction::AutoRenewOn:
            case BulkAction::AutoRenewOff:
                $this->actions->setAutoRenew($domain, $user, $run->action === BulkAction::AutoRenewOn);

                return null;

            case BulkAction::Lock:
            case BulkAction::Unlock:
                $locked = $run->action === BulkAction::Lock;

                // As the customer wants it already. A .fi domain has no lock to look at: locking takes its key away.
                if ($domain->status === DomainStatus::Active && $domain->tld()->firstOrFail()->backend !== RegistryBackend::FiEpp && $domain->transfer_lock === $locked) {
                    return null;
                }

                return $this->operation($this->actions->setLock($domain, $user, $locked, $run));

            case BulkAction::Nameservers:
                $hosts = is_array($details['nameservers'] ?? null) ? array_filter($details['nameservers'], is_string(...)) : [];
                $nameservers = NameserverInput::parse(implode("\n", $hosts), $domain, NameserverInput::most($domain->tld()->firstOrFail()));

                return $this->actions->hasNameservers($domain, $nameservers) ? null : $this->operation($this->actions->setNameservers($domain, $user, $nameservers, $run));

            case BulkAction::Template:
                $this->applyTemplate($domain, $user, $details);

                return null;

            default:
                throw new LogicException("A run can't {$run->action->value} domains itself.");
        }
    }

    /**
     * @param  array<string, mixed>  $details
     *
     * @throws ClientAreaProblem
     */
    private function applyTemplate(Domain $domain, User $user, array $details): void
    {
        $template = $this->templates->find(is_string($details['service'] ?? null) ? $details['service'] : '');
        $shown = is_array($details['shown'] ?? null) ? ($details['shown'][$domain->name] ?? null) : null;

        if ($template === null) {
            throw new ClientAreaProblem(__('That service is no longer offered.'));
        }

        // Left out when the changes were shown, and so not agreed to.
        if (! is_string($shown)) {
            throw new ClientAreaProblem(__('Left out: the changes shown didn’t include this domain.'));
        }

        $values = array_filter(is_array($details['values'] ?? null) ? $details['values'] : [], is_string(...));
        $this->applier->apply($this->zone($domain, $domain->name), $user, $template, is_string($details['host'] ?? null) ? $details['host'] : '', $values, null, $shown);
    }

    /**
     * @throws ClientAreaProblem
     */
    private function zone(?Domain $domain, string $name): DnsZone
    {
        return $domain?->dnsZone()->where('status', DnsZoneStatus::Active->value)->first()
            ?? throw new ClientAreaProblem(__(':domain has no zone on :brand DNS, so its records are changed where its DNS is.', ['domain' => LocaleFormat::domain($name)]));
    }

    /**
     * A run has waited for the owners as a whole, so nothing in it is held again.
     */
    private function operation(mixed $result): RegistryOperation
    {
        return $result instanceof RegistryOperation ? $result : throw new LogicException('A change in a bulk run was held on its own.');
    }

    /**
     * @throws ClientAreaProblem
     */
    private function guardRole(Account $account, User $user, BulkAction $action): void
    {
        if (! $action->allowedTo($user->roleIn($account))) {
            throw new ClientAreaProblem(__('Your role in this account doesn’t allow that.'));
        }
    }

    /**
     * Our own nameservers, as the form offers them.
     *
     * @return list<string>
     */
    public static function ourNameservers(): array
    {
        return DnsZones::nameservers();
    }
}
