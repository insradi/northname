<?php

namespace App\NameWatch;

use App\Enums\WatchStage;
use App\Models\NameWatch;
use Carbon\CarbonImmutable;

/**
 * When a watched name is looked at next (P65): once a night, at a minute of its own in the quiet hours, so the looks
 * spread out by themselves. Only names whose moment is near are looked at more often: at the minute a .fi or .ax name
 * becomes free, and every hour while a registry is deleting one.
 */
final class WatchSchedule
{
    /** A new look isn't worth its question sooner than this after the last, unless the name's moment is near. */
    private const APART_HOURS = 6;

    /** While a source says nothing, it is asked again every hour for this long, and then every night. */
    private const PATIENCE_HOURS = 36;

    /**
     * After a look that saw something.
     */
    public static function next(NameWatch $watch, CarbonImmutable $now): CarbonImmutable
    {
        // Seen once, and only the next look makes it true. For a name that seems free that can't wait.
        if ($watch->doubted_stage !== null) {
            return $watch->doubted_stage === WatchStage::Free ? $now->addMinutes(10) : $now->addHour();
        }

        $free = $watch->free_from;
        $night = self::night($watch->domain, $now);

        return match (true) {
            $free?->isFuture() === true => $night->min($free->addMinutes(2)),
            // Its time has come, and the registry is slower than its own rules.
            $free?->gt($now->subHours(2)) === true => $now->addMinutes(10),
            $free?->gt($now->subDays(3)) === true,
            $watch->stage === WatchStage::Deleting,
            $watch->stage === WatchStage::Withheld && $watch->stage_since?->gt($now->subDays(3)) === true => $now->addHour(),
            default => $night,
        };
    }

    /**
     * After a look that learned nothing.
     */
    public static function again(NameWatch $watch, CarbonImmutable $now): CarbonImmutable
    {
        $since = $watch->looked_at ?? $watch->created_at;

        return $watch->stage->isLeaving() || $since === null || $since->gt($now->subHours(self::PATIENCE_HOURS))
            ? $now->addHour()
            : self::night($watch->domain, $now);
    }

    /**
     * The name's own minute in the coming quiet hours.
     */
    public static function night(string $domain, CarbonImmutable $now): CarbonImmutable
    {
        $hours = max(1, config()->integer('northname.name_watch.quiet_hours'));
        $at = $now->utc()->startOfDay()->subDay()
            ->addHours(config()->integer('northname.name_watch.quiet_from'))
            ->addMinutes(crc32($domain) % ($hours * 60));

        while ($at->lt($now->addHours(self::APART_HOURS))) {
            $at = $at->addDay();
        }

        return $at;
    }
}
