<?php

namespace App\Jobs;

use App\Models\BulkRun;
use App\Portfolio\BulkRuns;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Goes through the domains of a bulk run (P66), a piece at a time: what isn't done after 40 seconds is left to the next job.
 * A job that dies leaves the rest waiting, and `portfolio:close` starts it again.
 */
class WorkThroughBulkRun implements ShouldQueue
{
    use Queueable;

    private const SECONDS = 40;

    public int $tries = 1;

    public int $timeout = 58;

    public function __construct(public int $runId) {}

    public function handle(BulkRuns $runs): void
    {
        $run = BulkRun::query()->find($this->runId);

        if ($run !== null && ! $runs->work($run, microtime(true) + self::SECONDS)) {
            self::dispatch($this->runId);
        }
    }
}
