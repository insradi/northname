<?php

namespace App\NameWatch;

use App\Node\Sleeper;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * How often the watch may ask each source (P65). Customers' searches, orders and renewals go through the same registries,
 * so the watch keeps to a small share of what each allows (`northname.name_watch.budgets`): evenly spread over the minute,
 * no more than so many in an hour, however many names are due or workers run.
 *
 * A source is a key of the budgets, or a key with a name behind it, which then has a budget of its own:
 * "rdap_server:rdap.example".
 */
class QuestionBudget
{
    private const MINUTE = 60_000;

    private const HOUR = 3_600_000;

    public function __construct(private readonly Sleeper $sleeper) {}

    /**
     * Waits for the next turn all of these sources allow, and takes it for one question. False when there is none now: the
     * questions of one of them are used up for this hour, or it asked to be left alone.
     */
    public function take(string ...$sources): bool
    {
        // The turn is written down before anybody waits for it, so that no two workers take the same one.
        $wait = Cache::lock('name-watch:turns', 10)->block(5, fn (): ?int => $this->turn($sources));

        if ($wait === null) {
            return false;
        }

        if ($wait > 0) {
            $this->sleeper->sleep($wait);
        }

        return true;
    }

    /**
     * The source asked for quiet, or turned a question down.
     */
    public function rest(string $source, int $seconds): void
    {
        Cache::put("name-watch:rest:{$source}", self::now() + $seconds * 1000, now()->addSeconds($seconds));
    }

    /**
     * @param  array<array-key, string>  $sources
     * @return int|null Milliseconds until the turn, or null when there is none
     */
    private function turn(array $sources): ?int
    {
        $now = self::now();
        $turn = $now;
        $asked = [];

        foreach ($sources as $source) {
            [$perMinute, $perHour] = config()->array('northname.name_watch.budgets.'.Str::before($source, ':'));
            $kept = Cache::get("name-watch:asked:{$source}");
            $asked[$source] = array_values(array_filter(is_array($kept) ? $kept : [], fn (mixed $at): bool => self::number($at) > $now - self::HOUR));

            if (self::number(Cache::get("name-watch:rest:{$source}")) > $now || count($asked[$source]) >= self::number($perHour)) {
                return null;
            }

            if ($asked[$source] !== []) {
                $turn = max($turn, self::number(end($asked[$source])) + intdiv(self::MINUTE, max(1, self::number($perMinute))));
            }
        }

        foreach ($asked as $source => $times) {
            Cache::put("name-watch:asked:{$source}", [...$times, $turn], now()->addHours(2));
        }

        return $turn - $now;
    }

    private static function now(): int
    {
        return (int) now()->getTimestampMs();
    }

    private static function number(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }
}
