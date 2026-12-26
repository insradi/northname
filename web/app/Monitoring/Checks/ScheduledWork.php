<?php

namespace App\Monitoring\Checks;

use App\Models\ScheduledRun;
use App\Monitoring\BaseCheck;
use App\Monitoring\CheckResult;
use App\Monitoring\ScheduledRuns;
use Carbon\CarbonImmutable;
use Cron\CronExpression;

/**
 * What runs by itself does run (P56): renewals, the emails before a domain expires, retention, the nightly checks. One run that
 * goes wrong shows in the admin only; a command that hasn't ended well since the time before last is told.
 */
class ScheduledWork extends BaseCheck
{
    /** What runs every minute may miss a few. */
    private const PATIENCE_MINUTES = 30;

    /** More names than this help nobody. */
    private const NAMED = 5;

    public function key(): string
    {
        return 'schedule';
    }

    public function label(): string
    {
        return 'Scheduled work';
    }

    public function run(): CheckResult
    {
        $now = CarbonImmutable::now('UTC');
        $runs = ScheduledRun::query()->get()->keyBy('command');
        $names = [];
        $late = [];
        $broke = [];

        foreach (ScheduledRuns::events() as $event) {
            $names[] = $name = ScheduledRuns::name($event);
            $run = $runs->get($name) ?? ScheduledRun::query()->create(['command' => $name, 'expected_from' => $now]);
            $good = $run->ended_well_at === null || $run->expected_from->gt($run->ended_well_at) ? $run->expected_from : $run->ended_well_at;
            $before = CarbonImmutable::instance((new CronExpression($event->expression))->getPreviousRunDate($now, 1, true));

            if ($good->lt($before) && $good->lt($now->subMinutes(self::PATIENCE_MINUTES))) {
                $late[] = "{$name} not since {$good->copy()->utc()->format('Y-m-d H:i')} UTC".($run->problem === null ? '' : " ({$run->problem})");
            } elseif ($run->problem !== null) {
                $broke[] = "{$name} at {$run->failed_at?->copy()->utc()->format('Y-m-d H:i')} UTC ({$run->problem})";
            }
        }

        // What is no longer scheduled.
        ScheduledRun::query()->whereNotIn('command', $names)->delete();

        return match (true) {
            $late !== [] => CheckResult::failing('Not done as it should: '.self::listed($late).'. The app’s log has the reason (storage/logs).'),
            $broke !== [] => CheckResult::warning('Went wrong the last time: '.self::listed($broke).'. It runs again at its next time; the app’s log has the reason (storage/logs).'),
            default => CheckResult::ok('All '.count($names).' scheduled commands do their work.'),
        };
    }

    /**
     * @param  list<string>  $lines
     */
    private static function listed(array $lines): string
    {
        $more = count($lines) - self::NAMED;

        return implode('; ', array_slice($lines, 0, self::NAMED)).($more > 0 ? "; and {$more} more" : '');
    }
}
