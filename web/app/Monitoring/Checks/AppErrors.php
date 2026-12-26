<?php

namespace App\Monitoring\Checks;

use App\Models\ErrorPage;
use App\Models\MonitorCheck;
use App\Monitoring\BaseCheck;
use App\Monitoring\CheckResult;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Nobody runs into an error (P73): no page, button or call from a program ended in one for a day (App\Monitoring\ErrorPages), and
 * nothing that is done in the background broke for good (`failed_jobs`: an email that can't be written, a zone that isn't published).
 *
 * Each is a mistake of the app's, and customers rarely write about one. So the first is told at once, one of a new kind within the
 * hour, and the rest once a day. A day without any ends it, which doesn't say that somebody has put it right.
 */
class AppErrors extends BaseCheck
{
    private const HOURS = 24;

    private const KEPT_DAYS = 30;

    /** More than this help nobody. */
    private const NAMED = 5;

    /** What a mail server doesn't take is for the check of email delivery, and in the mail log. */
    private const MAIL = 'Symfony\Component\Mailer\Exception\\';

    public function key(): string
    {
        return 'errors';
    }

    public function label(): string
    {
        return 'The app itself';
    }

    public function remindHours(): int
    {
        $told = MonitorCheck::query()->where('key', $this->key())->first()?->alerted_at;
        $isNew = $told !== null && array_any(self::recent(), fn (array $one): bool => $one['first']->gt($told));

        return $isNew ? 1 : self::HOURS;
    }

    public function run(): CheckResult
    {
        ErrorPage::query()->where('last_at', '<', now()->subDays(self::KEPT_DAYS))->delete();
        $recent = self::recent();

        if ($recent === []) {
            $last = ErrorPage::query()->latest('last_at')->first();

            return CheckResult::ok('Nobody ran into an error in the last '.self::HOURS.' hours.'.($last === null ? '' : " The last one was at {$last->last_at->utc()->format('Y-m-d H:i')} UTC, {$last->place}: {$last->error}. It comes back unless somebody has put it right."));
        }

        $lines = array_map(fn (array $one): string => $one['what'].' ('.($one['times'] === 1 ? 'once' : "{$one['times']} times").", last at {$one['last']->utc()->format('Y-m-d H:i')} UTC)", array_slice($recent, 0, self::NAMED));
        $more = count($recent) - self::NAMED;

        return CheckResult::failing('Somebody ran into an error: '.implode('; ', $lines).($more > 0 ? "; and {$more} more" : '').'. The app’s log has the whole story (storage/logs).');
    }

    /**
     * What broke in the last day, the latest first.
     *
     * @return list<array{what: string, times: int, first: CarbonImmutable, last: CarbonImmutable}>
     */
    private static function recent(): array
    {
        $since = now()->subHours(self::HOURS);
        $recent = [];

        foreach (ErrorPage::query()->where('last_at', '>=', $since)->get() as $page) {
            $recent[] = ['what' => "{$page->place}: {$page->error}", 'times' => $page->times, 'first' => $page->first_at->toImmutable(), 'last' => $page->last_at->toImmutable()];
        }

        foreach (self::failedWork($since->toImmutable()) as $what => $times) {
            $recent[] = ['what' => $what, 'times' => count($times), 'first' => min($times), 'last' => max($times)];
        }

        usort($recent, fn (array $a, array $b): int => $b['last'] <=> $a['last']);

        return $recent;
    }

    /**
     * Horizon keeps what it gave up on, with the error in full. Its first word is the kind.
     *
     * @return array<string, non-empty-list<CarbonImmutable>> What it was => when
     */
    private static function failedWork(CarbonImmutable $since): array
    {
        $work = [];
        $rows = DB::table('failed_jobs')
            ->selectRaw("json_unquote(json_extract(payload, '$.displayName')) as job, left(exception, 300) as error, failed_at")
            ->where('failed_at', '>=', $since)
            ->orderBy('failed_at')
            ->limit(1000)
            ->get();

        foreach ($rows as $row) {
            if (! str_starts_with((string) $row->error, self::MAIL)) {
                $kind = class_basename(preg_match('/^[\w\\\\]+/', (string) $row->error, $found) === 1 ? $found[0] : 'an error');
                $work[class_basename((string) $row->job)." in the background: {$kind}"][] = CarbonImmutable::parse((string) $row->failed_at, 'UTC');
            }
        }

        return $work;
    }
}
