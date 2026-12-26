<?php

namespace App\Monitoring;

use App\Models\ScheduledRun;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Str;
use Throwable;

/**
 * Writes down how the scheduled commands end (P56): renewals, retention, the nightly checks. One that breaks every night would
 * otherwise only say so in the log. Checks\ScheduledWork reads it.
 */
final class ScheduledRuns
{
    /** What runs every minute needn't be written down every minute. */
    private const FRESH_MINUTES = 4;

    /** Something is written down every few minutes. After a gap this long the scheduler was off: a move, a server closed for work. */
    private const BREAK_MINUTES = 30;

    public static function finished(ScheduledTaskFinished $event): void
    {
        // Laravel says "finished" of a command that ended with an error too, and "failed" right after.
        if (($event->task->exitCode ?? 0) === 0) {
            self::note($event->task, null);
        }
    }

    public static function failed(ScheduledTaskFailed $event): void
    {
        $code = $event->task->exitCode ?? 0;
        self::note($event->task, $code === 0 ? class_basename($event->exception) : "it ended with code {$code}");
    }

    /**
     * Everything that is scheduled.
     *
     * @return list<Event>
     */
    public static function events(): array
    {
        // routes/console.php is only read for the console, unless somebody asks.
        app(Kernel::class)->bootstrap();

        return array_values(app(Schedule::class)->events());
    }

    /**
     * What staff know a command by: "retention:apply".
     */
    public static function name(Event $event): string
    {
        return Str::limit($event->command === null ? $event->getSummaryForDisplay() : Str::after(Event::normalizeCommand($event->command), 'artisan '), 180);
    }

    private static function note(Event $event, ?string $problem): void
    {
        try {
            $newest = ScheduledRun::query()->max('updated_at');

            if (is_string($newest) && now()->subMinutes(self::BREAK_MINUTES)->gt($newest)) {
                // Nobody is late for what fell into the break.
                ScheduledRun::query()->update(['expected_from' => now()]);
            }

            $run = ScheduledRun::query()->firstOrNew(['command' => self::name($event)], ['expected_from' => now()]);

            if ($problem === null && $run->problem === null && $run->ended_well_at?->gt(now()->subMinutes(self::FRESH_MINUTES)) === true) {
                return;
            }

            $run->fill($problem === null ? ['ended_well_at' => now(), 'problem' => null] : ['failed_at' => now(), 'problem' => $problem])->save();
        } catch (Throwable $error) {
            // Notes are not worth stopping the scheduler for.
            report($error);
        }
    }
}
