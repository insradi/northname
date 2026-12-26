<?php

namespace App\Jobs;

use App\Api\Webhooks\Deliveries;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * One try at one webhook delivery (P74). It has a queue of its own, because it waits for somebody else's server. When it is
 * tried again is decided by App\Api\Webhooks\Deliveries, not by the queue.
 */
class DeliverWebhook implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 25;

    public function __construct(public int $delivery)
    {
        $this->onQueue('webhooks');
    }

    public function handle(Deliveries $deliveries): void
    {
        $deliveries->attempt($this->delivery);
    }
}
