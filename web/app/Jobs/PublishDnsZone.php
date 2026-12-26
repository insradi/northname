<?php

namespace App\Jobs;

use App\Dns\ZonePublisher;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Publishes one zone on Northname DNS (P41). Safe to run more than once: it always publishes the zone's whole current
 * state. While one is waiting in the queue another for the same zone is not added (the waiting one will see both
 * changes); once it runs, a new change queues a new one. Failures are kept on the zone and tried again by
 * `dns:publish`, not by the queue.
 */
class PublishDnsZone implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 60;

    public int $uniqueFor = 300;

    public function __construct(public int $zoneId) {}

    public function uniqueId(): string
    {
        return 'dns-zone-'.$this->zoneId;
    }

    public function handle(ZonePublisher $publisher): void
    {
        $publisher->publish($this->zoneId);
    }
}
