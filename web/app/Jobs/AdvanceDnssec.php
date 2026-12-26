<?php

namespace App\Jobs;

use App\Dns\DnssecProgress;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Takes the next DNSSEC step for one zone on Northname DNS (P41) right after a customer switches it on or off; the
 * rest of the way `dns:dnssec` moves it every five minutes. Safe to run at any time: a step that isn't due does
 * nothing.
 */
class AdvanceDnssec implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 60;

    public function __construct(public int $zoneId) {}

    public function handle(DnssecProgress $progress): void
    {
        $progress->advance($this->zoneId);
    }
}
