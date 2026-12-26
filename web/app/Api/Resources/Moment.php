<?php

namespace App\Api\Resources;

use Carbon\CarbonInterface;

/**
 * A point in time as the API writes it: UTC, to the second.
 */
final class Moment
{
    public static function of(mixed $at): ?string
    {
        return $at instanceof CarbonInterface ? $at->toImmutable()->utc()->format('Y-m-d\TH:i:s\Z') : null;
    }

    public static function now(): string
    {
        return (string) self::of(now());
    }
}
