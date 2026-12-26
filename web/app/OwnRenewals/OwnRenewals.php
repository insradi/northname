<?php

namespace App\OwnRenewals;

use App\Enums\OwnRenewalSource;
use App\Enums\StaffAbility;
use App\Models\OwnRenewal;
use App\Models\User;
use App\Support\Audit;
use App\Support\StaffAccess;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\DB;

/**
 * "Our renewals" (P55): what Northname itself must renew or pay. `detect()` keeps the rows found automatically up to
 * date, `remind()` tells the staff who handle them (owners and finance) at 60, 30 and 7 days and on the day.
 */
class OwnRenewals
{
    public function __construct(private readonly Detection $detection) {}

    /**
     * Brings every detected row up to date and removes the ones nothing finds any more. Returns how many there are.
     */
    public function detect(): int
    {
        $seen = [];

        foreach ($this->detection->all() as $found) {
            $seen[] = $found->key;
            $renewal = OwnRenewal::query()->firstOrNew(['detector_key' => $found->key]);

            $renewal->fill([
                'source' => OwnRenewalSource::Detected,
                'category' => $found->category,
                'title' => $found->title,
                'renews_itself' => $found->renewsItself,
                'problem' => $found->problem,
                'checked_at' => now(),
            ]);

            // A date that couldn't be read this time stays as it was last read.
            if ($found->dueOn !== null || $found->problem === null) {
                $renewal->due_on = $found->dueOn;
            }

            if ($found->detail !== null || $found->problem === null) {
                $renewal->setAttribute('detail', $found->detail);
            }

            $renewal->save();
        }

        OwnRenewal::query()->where('source', OwnRenewalSource::Detected->value)->whereNotIn('detector_key', $seen)->delete();

        return count($seen);
    }

    /**
     * Sends the latest reminder due for each row, once per due date and level. Returns how many went out.
     */
    public function remind(?CarbonInterface $today = null): int
    {
        $staff = User::query()->where('is_staff', true)->get()
            ->filter(fn (User $user): bool => StaffAccess::allows(StaffAbility::ManageOwnRenewals, $user));
        $sent = 0;

        foreach (OwnRenewal::query()->whereNotNull('due_on')->get() as $renewal) {
            $left = $renewal->daysLeft($today);
            $dueOn = $renewal->due_on?->toDateString();

            if ($left === null || $dueOn === null) {
                continue;
            }

            $reached = array_filter($renewal->category->remindDays(), fn (int $days): bool => $left <= $days);

            if ($reached === []) {
                continue;
            }

            $already = DB::table('own_renewal_reminders')
                ->where('own_renewal_id', $renewal->getKey())
                ->where('due_on', $dueOn)
                ->pluck('days')
                ->map(fn (mixed $days): int => (int) $days)
                ->all();

            // Only the latest reminder due goes out, so a row found 10 days before never gets the 60-day one.
            if (in_array(min($reached), $already, true)) {
                continue;
            }

            foreach ($reached as $days) {
                DB::table('own_renewal_reminders')->insertOrIgnore([
                    'own_renewal_id' => $renewal->getKey(),
                    'due_on' => $dueOn,
                    'days' => $days,
                    'sent_at' => now(),
                ]);
            }

            if ($staff->isNotEmpty()) {
                $notification = Notification::make()
                    ->title('Our renewals: '.$renewal->getAttribute('title'))
                    ->body(self::reminderText($renewal, $left));

                ($left <= 7 ? $notification->danger() : $notification->warning())->sendToDatabase($staff);
            }

            $sent++;
        }

        return $sent;
    }

    /**
     * Staff renewed something they entered: it is next due on $next. Audited.
     */
    public function markRenewed(OwnRenewal $renewal, CarbonInterface $next, User $by): void
    {
        $previous = $renewal->due_on?->toDateString();
        $nextDue = CarbonImmutable::parse($next->toDateString(), 'UTC');

        $renewal->due_on = $nextDue;
        $renewal->saveQuietly();

        Audit::record('own_renewal.renewed', $by, [
            'renewal' => $renewal->getKey(),
            'title' => $renewal->getAttribute('title'),
            'from' => $previous,
            'to' => $nextDue->toDateString(),
        ]);
    }

    /**
     * No date is "not known" only when the last check couldn't read one; otherwise nothing is due (a balance that
     * covers the year).
     */
    public static function when(?int $daysLeft, bool $unread = false): string
    {
        return match (true) {
            $daysLeft === null => $unread ? 'date not known' : 'nothing due',
            $daysLeft > 1 => "in {$daysLeft} days",
            $daysLeft === 1 => 'tomorrow',
            $daysLeft === 0 => 'today',
            $daysLeft === -1 => 'yesterday',
            default => abs($daysLeft).' days ago',
        };
    }

    private static function reminderText(OwnRenewal $renewal, int $left): string
    {
        $text = 'Due on '.$renewal->due_on?->toDateString().' ('.self::when($left).').';

        if ($renewal->renews_itself) {
            $text .= ' It should have renewed by itself by now, so something is stuck.';
        }

        $problem = $renewal->problem;

        return $problem === null ? $text : $text.' Last check: '.$problem;
    }
}
