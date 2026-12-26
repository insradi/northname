<?php

namespace App\Node;

class UsleepSleeper implements Sleeper
{
    public function sleep(int $milliseconds): void
    {
        usleep(max(0, $milliseconds) * 1000);
    }
}
