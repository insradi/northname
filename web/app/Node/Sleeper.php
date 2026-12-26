<?php

namespace App\Node;

/**
 * Waiting between polls. Tests replace it to run a simulated worker instead of sleeping.
 */
interface Sleeper
{
    public function sleep(int $milliseconds): void;
}
