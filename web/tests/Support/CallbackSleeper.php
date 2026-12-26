<?php

namespace Tests\Support;

use App\Node\Sleeper;
use Closure;

/**
 * Instead of sleeping, runs a callback (usually a simulated worker's work loop).
 */
final class CallbackSleeper implements Sleeper
{
    public int $calls = 0;

    public function __construct(private readonly Closure $callback) {}

    public function sleep(int $milliseconds): void
    {
        $this->calls++;
        ($this->callback)();
    }
}
