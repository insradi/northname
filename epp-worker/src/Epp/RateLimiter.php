<?php

namespace Northname\EppWorker\Epp;

use Northname\EppWorker\Clock;

/**
 * Traficom accepts at most 30 messages a minute per EPP user and delays answers beyond that (EPP_interface.pdf §2.2).
 * The worker stays under a lower limit itself, so its answers are never held back by the registry.
 */
final class RateLimiter
{
    /** @var list<float> */
    private array $sent = [];

    public function __construct(private readonly Clock $clock, private readonly int $perMinute) {}

    public function recent(): int
    {
        $now = $this->clock->now();

        return count(array_filter($this->sent, fn (float $at): bool => $at > $now - 60));
    }

    public function acquire(): void
    {
        while (true) {
            $now = $this->clock->now();
            $this->sent = array_values(array_filter($this->sent, fn (float $at): bool => $at > $now - 60));

            if (count($this->sent) < $this->perMinute) {
                $this->sent[] = $now;

                return;
            }

            $this->clock->sleep(max(0.05, $this->sent[0] + 60 - $now));
        }
    }
}
