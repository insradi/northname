<?php

namespace App\NameWatch;

use App\Enums\RegistryBackend;
use App\Enums\WatchEnd;
use App\Enums\WatchStage;
use App\Models\NameWatch;
use App\Support\Localization\LocaleFormat;
use Carbon\CarbonImmutable;

/**
 * How a watched name reads in the client area (P65), in the reader's language. Badges are [label, tone], as in
 * App\ClientArea\Labels.
 */
final class WatchTexts
{
    /**
     * @return array{0: string, 1: string}
     */
    public static function status(NameWatch $watch): array
    {
        return match (true) {
            $watch->end_reason === WatchEnd::Yours => [__('Yours now'), 'ok'],
            $watch->end_reason === WatchEnd::Time => [__('No longer watched'), 'muted'],
            default => match ($watch->stage) {
                WatchStage::New => [__('Looking…'), 'busy'],
                WatchStage::Taken => [__('Taken'), 'muted'],
                WatchStage::Expired => [__('Expired'), 'busy'],
                WatchStage::Redemption => [__('In redemption'), 'busy'],
                WatchStage::Deleting => [__('Being deleted'), 'busy'],
                WatchStage::Withheld => [__('Not given out'), 'muted'],
                WatchStage::Free => [__('Free'), 'ok'],
            },
        };
    }

    /**
     * What that means, and what comes next.
     */
    public static function about(NameWatch $watch): string
    {
        if ($watch->end_reason === WatchEnd::Yours) {
            return __('It is in your account now, so we have stopped watching it.');
        }

        if ($watch->end_reason === WatchEnd::Time) {
            return __('We stopped watching it on :date, because nobody asked us to go on.', ['date' => LocaleFormat::date($watch->ended_at ?? now())]);
        }

        return match ($watch->stage) {
            WatchStage::New => __('We are looking it up. This page shows what we find.'),
            WatchStage::Taken => $watch->expires_at === null
                ? __('Somebody has it. For this ending we can’t see for how long, only whether the name is free.')
                : __('Somebody has it until :date.', ['date' => self::day($watch, $watch->expires_at)]),
            WatchStage::Expired => self::expired($watch),
            WatchStage::Redemption => __('It wasn’t renewed in time. For about a month only its old holder can bring it back. If that doesn’t happen, the registry deletes it.'),
            WatchStage::Deleting => __('The registry is deleting it, and nobody can bring it back. It usually becomes free within a week. We look every hour.'),
            WatchStage::Withheld => __('Nobody has it, but the registry doesn’t give it out right now.'),
            WatchStage::Free => __('It became free on :date, and our watch ended there.', ['date' => LocaleFormat::date($watch->stage_since ?? now())]),
        };
    }

    /**
     * When a name becomes free if nobody renews it: to the minute for .fi, in the registry's own time, and the day for .ax.
     */
    public static function freeFrom(CarbonImmutable $at, bool $toTheMinute): string
    {
        return $toTheMinute
            ? __(':time, Finnish time', ['time' => LocaleFormat::dateTime($at->setTimezone(NameLookup::FINNISH))])
            : LocaleFormat::date($at);
    }

    /**
     * Whether the registry of a name goes by the minute.
     */
    public static function toTheMinute(NameWatch $watch): bool
    {
        return $watch->tld?->backend === RegistryBackend::FiEpp;
    }

    /**
     * A day as the name's registry counts them.
     */
    public static function day(NameWatch $watch, CarbonImmutable $at): string
    {
        return LocaleFormat::date(self::toTheMinute($watch) ? $at->setTimezone(NameLookup::FINNISH) : $at);
    }

    private static function expired(NameWatch $watch): string
    {
        $date = $watch->expires_at === null ? '–' : self::day($watch, $watch->expires_at);
        $free = $watch->free_from;

        return match (true) {
            $free === null => __('It expired on :date. Its holder can usually still renew it for some weeks.', ['date' => $date]),
            $free->isFuture() => __('It expired on :date. Its holder can renew it until :time. If nobody does, anyone can register it after that.', ['date' => $date, 'time' => self::freeFrom($free, self::toTheMinute($watch))]),
            default => __('It expired on :date, and the time to renew it is over. It can become free at any moment, so we look often.', ['date' => $date]),
        };
    }
}
