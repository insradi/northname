<?php

namespace App\Monitoring;

use Laravel\Horizon\Contracts\MasterSupervisorRepository;
use Laravel\Horizon\Contracts\WorkloadRepository;
use Throwable;

/**
 * What Horizon says about this environment's queue workers (P04): how many of its masters run, how many are paused,
 * and the longest a job waits now, in seconds. Read from Redis, where Horizon keeps a master only while it lives.
 */
class QueueWorkerStatus
{
    /**
     * @return array{running: int, paused: int, longest_wait: int, longest_queue: ?string}|null Null when Redis won't answer.
     */
    public function current(): ?array
    {
        try {
            $masters = app(MasterSupervisorRepository::class)->all();
            $workload = app(WorkloadRepository::class)->get();
        } catch (Throwable) {
            return null;
        }

        $running = 0;
        $paused = 0;

        foreach ($masters as $master) {
            $status = is_object($master) ? (get_object_vars($master)['status'] ?? null) : null;

            if ($status === 'paused') {
                $paused++;
            } elseif (is_string($status)) {
                $running++;
            }
        }

        $longest = 0;
        $queue = null;

        foreach ($workload as $row) {
            if ((int) $row['wait'] > $longest) {
                $longest = (int) $row['wait'];
                $queue = $row['name'];
            }
        }

        return ['running' => $running, 'paused' => $paused, 'longest_wait' => $longest, 'longest_queue' => $queue];
    }
}
