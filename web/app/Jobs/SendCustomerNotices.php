<?php

namespace App\Jobs;

use App\Notices\NoticeSender;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Sends notices to customers (P56), one job at a time: `notices:send` starts the next every minute while anybody is left.
 */
class SendCustomerNotices implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 58;

    /** A job that was killed keeps the next one waiting for no longer than this. */
    public int $uniqueFor = 120;

    public function handle(NoticeSender $sender): void
    {
        $sender->run();
    }
}
