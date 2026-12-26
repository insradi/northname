<?php

namespace App\Jobs;

use App\NameWatch\WatchRun;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Looks at the watched names that are due (P65), one job at a time: `names:look` starts the next every minute while any
 * are left.
 */
class LookAtWatchedNames implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 58;

    /** A job that was killed keeps the next one waiting for no longer than this. */
    public int $uniqueFor = 120;

    public function handle(WatchRun $run): void
    {
        $run->run();
    }
}
