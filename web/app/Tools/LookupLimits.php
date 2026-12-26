<?php

namespace App\Tools;

use App\Privacy\IpAddress;
use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;

/**
 * How much the free tools do (P70, `northname.tools`): so many look-ups a minute and a day for one visitor, only so many at the
 * same time for everybody together, and so many questions to a registry we ask ourselves. Each look-up keeps a worker of the
 * website busy and asks other people's servers, so without limits a script could do harm to both.
 */
class LookupLimits
{
    /** Seconds after which a place counts as free again, whatever became of the look-up in it. */
    private const LONGEST = 90;

    /**
     * Counts one look-up of a visitor. Null when it may go ahead, or the seconds to wait.
     */
    public function take(string $ip): ?int
    {
        $visitor = IpAddress::subscriber($ip);
        $spans = ['minute' => 60, 'day' => 86400];

        foreach ($spans as $span => $seconds) {
            if (RateLimiter::tooManyAttempts("tools:{$span}:{$visitor}", config()->integer("northname.tools.per_{$span}"))) {
                return max(1, RateLimiter::availableIn("tools:{$span}:{$visitor}"));
            }
        }

        foreach ($spans as $span => $seconds) {
            RateLimiter::hit("tools:{$span}:{$visitor}", $seconds);
        }

        return null;
    }

    /**
     * Runs a look-up in one of the places there are, or returns null when all of them are taken.
     *
     * @template T
     *
     * @param  Closure(): T  $look
     * @return T|null
     */
    public function run(Closure $look): mixed
    {
        foreach (range(1, config()->integer('northname.tools.at_once')) as $place) {
            $lock = Cache::lock("tools:place:{$place}", self::LONGEST);

            if ($lock->get()) {
                try {
                    return $look();
                } finally {
                    $lock->release();
                }
            }
        }

        return null;
    }

    /**
     * Whether a registry may be asked once more by us, whoever wants to know.
     */
    public function mayAsk(string $source): bool
    {
        [$perMinute, $perHour] = config()->array('northname.tools.asked_by_us');

        foreach ([60 => $perMinute, 3600 => $perHour] as $seconds => $most) {
            if (RateLimiter::tooManyAttempts("tools:source:{$source}:{$seconds}", (int) $most)) {
                return false;
            }
        }

        RateLimiter::hit("tools:source:{$source}:60", 60);
        RateLimiter::hit("tools:source:{$source}:3600", 3600);

        return true;
    }
}
