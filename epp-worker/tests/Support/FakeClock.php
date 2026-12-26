<?php

namespace Tests\Support;

use Northname\EppWorker\Clock;

/**
 * Real time that can be pushed forward: sleeping advances it instead of waiting.
 */
final class FakeClock implements Clock
{
    private float $offset = 0.0;

    /** @var list<float> */
    public array $slept = [];

    public function now(): float
    {
        return microtime(true) + $this->offset;
    }

    public function sleep(float $seconds): void
    {
        $this->slept[] = $seconds;
        $this->offset += max(0.0, $seconds);
    }

    public function advance(float $seconds): void
    {
        $this->offset += $seconds;
    }
}
