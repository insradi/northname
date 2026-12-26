<?php

namespace App\Health;

use App\ClientArea\ClientAreaProblem;
use App\Enums\DomainStatus;
use App\Jobs\CheckDomainHealth;
use App\Models\Domain;
use App\Models\DomainHealthCheck;
use App\Models\User;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Running and keeping domains' health checks (P64): the nightly run for every active domain, and a check a customer
 * asks for, queued and allowed once per `northname.health.on_demand_seconds` per domain. Only the latest result of
 * each domain is kept.
 */
class HealthChecks
{
    public function __construct(private readonly DomainHealth $health) {}

    /**
     * Checks the domain now and keeps the result.
     */
    public function run(Domain $domain): DomainHealthCheck
    {
        $started = microtime(true);
        $report = $this->health->check($domain);

        return DomainHealthCheck::query()->updateOrCreate(['domain_id' => $domain->id], [
            'status' => $report->status(),
            'findings' => array_map(fn (Finding $finding): array => $finding->toArray(), $report->findings),
            'checked_at' => now(),
            'duration_ms' => (int) round((microtime(true) - $started) * 1000),
            'requested_at' => null,
            'requested_by' => null,
        ]);
    }

    /**
     * A customer's "Check now": queued, and at most once per domain in `on_demand_seconds`.
     *
     * @throws ClientAreaProblem
     */
    public function request(Domain $domain, User $user): void
    {
        if ($domain->status !== DomainStatus::Active) {
            throw new ClientAreaProblem(__('Only active domains are checked.'));
        }

        $key = 'domain-health:'.$domain->id;

        if (RateLimiter::tooManyAttempts($key, 1)) {
            throw new ClientAreaProblem(__('The domain was checked a moment ago. Try again in :seconds seconds.', ['seconds' => RateLimiter::availableIn($key)]));
        }

        RateLimiter::hit($key, config()->integer('northname.health.on_demand_seconds'));
        DomainHealthCheck::query()->updateOrCreate(['domain_id' => $domain->id], ['requested_at' => now(), 'requested_by' => $user->id]);

        CheckDomainHealth::dispatch($domain->id);
    }

    /**
     * Queues the nightly checks: every active domain not checked in the last `fresh_hours`, spread over
     * `spread_minutes` so the nameservers of a customer with many domains aren't asked all at once.
     *
     * @return int How many were queued
     */
    public function queueDue(): int
    {
        $fresh = now()->subHours(config()->integer('northname.health.fresh_hours'));
        $ids = Domain::query()
            ->where('status', DomainStatus::Active->value)
            ->whereDoesntHave('healthCheck', fn ($query) => $query->where('checked_at', '>=', $fresh))
            ->orderBy('id')
            ->pluck('id')
            ->all();

        $spread = config()->integer('northname.health.spread_minutes') * 60;

        foreach (array_values($ids) as $index => $id) {
            CheckDomainHealth::dispatch((int) $id)->delay(now()->addSeconds(intdiv($index * $spread, max(1, count($ids)))));
        }

        return count($ids);
    }
}
