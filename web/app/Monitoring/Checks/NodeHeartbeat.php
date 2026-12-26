<?php

namespace App\Monitoring\Checks;

use App\Models\NodeStatus;
use App\Monitoring\BaseCheck;
use App\Monitoring\CheckResult;
use Carbon\CarbonInterface;

/**
 * The EPP worker on node (P04): its heartbeat, every 30 s through the tunnel, is recent. No heartbeat means the worker
 * stopped, node is down or the tunnel is, and .fi registry work waits. Each environment watches its own worker.
 */
class NodeHeartbeat extends BaseCheck
{
    public function key(): string
    {
        return 'node';
    }

    public function label(): string
    {
        return 'EPP worker on node';
    }

    public function applies(): bool
    {
        return config()->boolean('northname.node_api.in_use');
    }

    public function run(): CheckResult
    {
        $status = NodeStatus::current();
        $at = $status?->getAttribute('last_heartbeat_at');

        if ($status === null || ! $at instanceof CarbonInterface) {
            return CheckResult::warning('No EPP worker has reported to '.app()->environment().' yet (infra/scripts/08-epp-worker.sh).');
        }

        if (! $status->isOnline()) {
            return CheckResult::failing('No heartbeat from node since '.$at->copy()->utc()->format('Y-m-d H:i').' UTC: the worker (northname-epp-worker@'.app()->environment().'), node or the tunnel is down, and .fi registry work waits.');
        }

        return CheckResult::ok('Heartbeat '.$at->diffForHumans().($status->worker_version === null ? '' : ', worker '.$status->worker_version).'.');
    }
}
