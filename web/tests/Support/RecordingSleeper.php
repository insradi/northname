<?php

namespace Tests\Support;

use App\Node\Sleeper;

/**
 * Records how long the code wanted to wait, without waiting.
 */
final class RecordingSleeper implements Sleeper
{
    /** @var list<int> */
    public array $slept = [];

    public function sleep(int $milliseconds): void
    {
        $this->slept[] = $milliseconds;
    }
}
