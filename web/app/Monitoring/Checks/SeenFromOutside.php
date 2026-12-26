<?php

namespace App\Monitoring\Checks;

use App\Models\OutsideWatcher;
use App\Monitoring\BaseCheck;
use App\Monitoring\CheckResult;
use App\Monitoring\OutsideWatch;
use App\ServiceBox\ServiceBox;
use Illuminate\Support\Collection;

/**
 * Somebody looks at the installation from outside (P56, OutsideWatch). Without it nobody hears when the server itself is gone.
 */
class SeenFromOutside extends BaseCheck
{
    public function key(): string
    {
        return 'outside';
    }

    public function label(): string
    {
        return 'Looked at from outside';
    }

    public function serverWide(): bool
    {
        return true;
    }

    public function confirmMinutes(): int
    {
        // A server that was closed for a while, or comes back from a backup, wasn't there to be looked at.
        return 15;
    }

    public function run(): CheckResult
    {
        $watchers = OutsideWatcher::query()->orderBy('name')->get()
            ->reject(fn (OutsideWatcher $watcher): bool => $watcher->name === OutsideWatch::BOX && ! ServiceBox::inUse())
            ->values();
        $minutes = config()->integer('northname.monitoring.outside_silent_minutes');
        $silent = $watchers->filter(fn (OutsideWatcher $watcher): bool => $watcher->last_seen_at === null || $watcher->last_seen_at->lt(now()->subMinutes($minutes)))->values();

        if ($watchers->isEmpty()) {
            return CheckResult::warning('Nobody looks from outside, so nobody hears of it when this server is gone: "Look from another machine" above, and docs/runbooks/monitoring.md.');
        }

        if ($silent->isEmpty()) {
            return CheckResult::ok('Last looked: '.self::told($watchers).'.');
        }

        // One that has never looked isn't set up yet.
        if ($silent->count() < $watchers->count() || $silent->every(fn (OutsideWatcher $watcher): bool => $watcher->last_seen_at === null)) {
            return CheckResult::warning('Not looking: '.self::told($silent).'. Its timer there, or "Stop expecting a machine" above.');
        }

        return CheckResult::failing("Nobody has looked from outside for {$minutes} minutes: ".self::told($silent).'. If this server went down now, nobody would hear of it.');
    }

    /**
     * @param  Collection<int, OutsideWatcher>  $watchers
     */
    private static function told(Collection $watchers): string
    {
        return $watchers->map(fn (OutsideWatcher $watcher): string => $watcher->name.' '.($watcher->last_seen_at === null ? 'never yet' : 'at '.$watcher->last_seen_at->copy()->utc()->format('Y-m-d H:i').' UTC'))->implode(', ');
    }
}
