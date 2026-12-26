<?php

namespace App\Jobs;

use App\Enums\DomainStatus;
use App\Health\HealthChecks;
use App\Models\Domain;
use App\Models\DomainHealthCheck;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * One domain's health check (P64). Never two at once for the same domain; a check that fails is simply run again the
 * next night, or when the customer asks.
 */
class CheckDomainHealth implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 58;

    public int $uniqueFor = 600;

    public function __construct(public int $domainId) {}

    public function uniqueId(): string
    {
        return 'domain-health-'.$this->domainId;
    }

    public function handle(HealthChecks $checks): void
    {
        $domain = Domain::query()->find($this->domainId);

        if (! $domain instanceof Domain || $domain->status !== DomainStatus::Active) {
            DomainHealthCheck::query()->where('domain_id', $this->domainId)->update(['requested_at' => null, 'requested_by' => null]);

            return;
        }

        $checks->run($domain);
    }
}
