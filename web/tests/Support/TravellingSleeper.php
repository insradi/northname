<?php

namespace Tests\Support;

use App\Node\Sleeper;
use Illuminate\Support\Carbon;

/**
 * Moves the test's clock on by the time the code wanted to wait, so hours of waiting take no time and still show.
 */
final class TravellingSleeper implements Sleeper
{
    public function sleep(int $milliseconds): void
    {
        Carbon::setTestNow(Carbon::now()->addMilliseconds($milliseconds));
    }
}
