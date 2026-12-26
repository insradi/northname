<?php

namespace App\Jobs;

use App\Registry\Pipeline\OperationRunner;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Runs one registry operation. Safe to deliver more than once: the runner claims the operation under a row lock
 * and does nothing if it isn't due. Retries are scheduled by the pipeline, not by the queue.
 */
class RunRegistryOperation implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    /** Below the Redis queue's retry_after (90 s), so a slow call isn't handed to a second worker. */
    public int $timeout = 80;

    public function __construct(public int $operationId)
    {
        $this->onQueue('registry');
    }

    public function handle(OperationRunner $runner): void
    {
        $runner->run($this->operationId);
    }
}
