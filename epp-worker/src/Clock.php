<?php

namespace Northname\EppWorker;

/**
 * Time and waiting, behind an interface so tests don't sleep.
 */
interface Clock
{
    /** Unix time in seconds, with microseconds. */
    public function now(): float;

    public function sleep(float $seconds): void;
}
