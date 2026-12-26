<?php

namespace App\Monitoring\Checks;

use App\Models\NameWatch;
use App\Models\Tld;
use App\Monitoring\BaseCheck;
use App\Monitoring\CheckResult;
use Illuminate\Database\Eloquent\Builder;

/**
 * The names customers have us watch (P65) are looked at every night. One that hasn't been for two days may become free
 * without its customer hearing of it: a source turns us down, or there are more names than questions we may ask.
 */
class WatchedNames extends BaseCheck
{
    private const HOURS = 48;

    public function key(): string
    {
        return 'watched_names';
    }

    public function label(): string
    {
        return 'Watched names';
    }

    public function applies(): bool
    {
        return self::watches()->exists();
    }

    public function run(): CheckResult
    {
        $all = self::watches()->distinct()->count('domain');
        $before = now()->subHours(self::HOURS);
        $late = self::watches()->whereRaw('coalesce(looked_at, created_at) < ?', [$before]);
        $count = (clone $late)->distinct()->count('domain');

        if ($count === 0) {
            return CheckResult::ok("Every watched name ({$all}) was looked up within the last two days.");
        }

        $why = $late->whereNotNull('problem')->latest('updated_at')->value('problem');

        return CheckResult::warning("{$count} of {$all} watched names haven’t been looked up for two days".(is_string($why) ? ": {$why}" : ': there are more of them than questions we may ask in a day (northname.name_watch.budgets).').' See Registry → Watched names.');
    }

    /**
     * An ending we don't sell any more isn't asked about.
     *
     * @return Builder<NameWatch>
     */
    private static function watches(): Builder
    {
        return NameWatch::query()->whereNull('ended_at')->whereHas('tld', fn (Builder $tld): Builder => $tld->where(Tld::OPEN));
    }
}
