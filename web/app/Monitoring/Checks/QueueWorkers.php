<?php

namespace App\Monitoring\Checks;

use App\Monitoring\BaseCheck;
use App\Monitoring\CheckResult;
use App\Monitoring\QueueWorkerStatus;

/**
 * This environment's queue workers (P04): Horizon runs, isn't paused, and keeps up. Without them registry operations,
 * customers' emails and DNS publishing all wait.
 */
class QueueWorkers extends BaseCheck
{
    public function __construct(private readonly QueueWorkerStatus $workers) {}

    public function key(): string
    {
        return 'queue';
    }

    public function label(): string
    {
        return 'Queue workers (Horizon)';
    }

    public function confirmMinutes(): int
    {
        return 10;
    }

    public function run(): CheckResult
    {
        $status = $this->workers->current();
        $unit = 'northname-horizon@'.app()->environment();

        if ($status === null) {
            return CheckResult::unknown('Redis didn’t answer, so Horizon’s state isn’t known.');
        }

        if ($status['running'] === 0) {
            return CheckResult::failing(($status['paused'] > 0 ? 'Horizon is paused' : 'Horizon isn’t running')
                .": registry operations, emails and DNS publishing wait (systemctl status {$unit}).");
        }

        $limit = config()->integer('northname.monitoring.queue_wait_seconds');

        if ($status['longest_wait'] > $limit) {
            return CheckResult::failing('Horizon expects the '.($status['longest_queue'] ?? 'busiest').' queue to take '.intdiv($status['longest_wait'], 60).' minutes to clear: the workers aren’t keeping up or a job is stuck.');
        }

        return CheckResult::ok('Horizon is running'.($status['longest_wait'] > 0 ? ', longest expected wait '.$status['longest_wait'].' s' : ', no queue waiting').'.');
    }
}
