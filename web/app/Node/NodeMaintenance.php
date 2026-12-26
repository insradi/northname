<?php

namespace App\Node;

use App\Enums\NodeJobStatus;
use App\Models\NodeJob;
use App\Models\NodeStatus;
use App\Support\Audit;
use Carbon\CarbonInterface;

/**
 * Runs every minute (`node:maintenance`): the stale-heartbeat alert, expiring overdue jobs, and removing old payloads.
 */
class NodeMaintenance
{
    public function __construct(
        private readonly NodeJobBroker $broker,
        private readonly NodeAlerts $alerts,
    ) {}

    /**
     * @return array{alerted: bool, expired: int, scrubbed: int, deleted: int}
     */
    public function run(): array
    {
        return [
            'alerted' => $this->checkHeartbeat(),
            'expired' => $this->broker->expireOverdue(),
            'scrubbed' => $this->scrub(),
            'deleted' => NodeJob::query()
                ->whereIn('status', $this->finishedStatuses())
                ->where('updated_at', '<', now()->subDays(30))
                ->delete(),
        ];
    }

    /**
     * Alert once per outage, and only for a worker that has reported before.
     */
    private function checkHeartbeat(): bool
    {
        $status = NodeStatus::current();
        $last = $status?->getAttribute('last_heartbeat_at');

        if ($status === null || ! $last instanceof CarbonInterface || $status->isOnline() || $status->getAttribute('offline_alerted_at') !== null) {
            return false;
        }

        $status->update(['offline_alerted_at' => now()]);
        Audit::record('node.offline', null, ['last_heartbeat_at' => $last->toIso8601String()]);
        $this->alerts->offline($last);

        return true;
    }

    /**
     * Late results and payloads of finished jobs can hold personal data or auth codes: keep them at most an hour.
     */
    private function scrub(): int
    {
        return NodeJob::query()
            ->whereIn('status', $this->finishedStatuses())
            ->where('updated_at', '<', now()->subHour())
            ->where(function ($query): void {
                $query->whereNotNull('payload')->orWhereNotNull('result');
            })
            ->update(['payload' => null, 'result' => null]);
    }

    /**
     * @return list<string>
     */
    private function finishedStatuses(): array
    {
        return [NodeJobStatus::Completed->value, NodeJobStatus::Failed->value, NodeJobStatus::Expired->value];
    }
}
