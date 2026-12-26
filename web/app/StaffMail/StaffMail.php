<?php

namespace App\StaffMail;

use App\Models\User;
use App\Settings\Groups\EmailSettings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use stdClass;

/**
 * Tells staff by email what waits for them in the admin (P56): an order to look at, a request to answer, a balance running out.
 * Nobody keeps the admin open all day. What a person hasn't seen there within a few minutes goes to their own address, all of it
 * in one email, and not another one for a while unless something is urgent.
 *
 * Only the headlines go out, so a title must never name a customer or carry anything one has written: that stays in its body.
 */
final class StaffMail
{
    /** What is older has been waiting for another reason: email was off, or nobody could be written to. */
    private const NEWS_HOURS = 24;

    public function __construct(private readonly EmailSettings $settings) {}

    /**
     * @return int How many people were written to
     */
    public function run(): int
    {
        if (! $this->settings->tellsStaff()) {
            return 0;
        }

        $waiting = DB::table('notifications')
            ->where('notifiable_type', (new User)->getMorphClass())
            ->whereNull('read_at')
            ->whereNull('emailed_at')
            ->whereBetween('created_at', [now()->subHours(self::NEWS_HOURS), now()->subMinutes(config()->integer('northname.staff_mail.wait_minutes'))])
            ->orderBy('created_at')
            ->get(['id', 'notifiable_id', 'data', 'created_at'])
            ->groupBy('notifiable_id');
        $told = 0;

        foreach ($waiting as $id => $rows) {
            $staff = User::query()->where('is_staff', true)->where('wants_admin_emails', true)->whereNull('closed_at')->find($id);

            if ($staff !== null && $this->tell($staff, $rows)) {
                $told++;
            }
        }

        return $told;
    }

    /**
     * @param  Collection<int, stdClass>  $rows
     */
    private function tell(User $staff, Collection $rows): bool
    {
        $news = [];
        $urgent = false;

        foreach ($rows as $row) {
            $data = json_decode((string) $row->data, true);
            $title = is_array($data) && is_string($data['title'] ?? null) ? trim(strip_tags($data['title'])) : '';

            // Monitoring has written about this one itself, at once (MonitoringAlerts).
            if ($title === '' || in_array(mb_strtolower($staff->email), (array) ($data['viewData']['emailed_to'] ?? []), true)) {
                continue;
            }

            $news[] = ['title' => $title, 'at' => CarbonImmutable::parse((string) $row->created_at, 'UTC')->format('H:i')];
            $urgent = $urgent || ($data['status'] ?? null) === 'danger';
        }

        if ($news !== [] && ! $urgent && $this->toldLately($staff)) {
            return false;
        }

        DB::table('notifications')->whereIn('id', $rows->pluck('id')->all())->update(['emailed_at' => now()]);

        if ($news === []) {
            return false;
        }

        $staff->notify((new AdminNews($news))->locale('en'));

        return true;
    }

    private function toldLately(User $staff): bool
    {
        return DB::table('notifications')
            ->where('notifiable_type', $staff->getMorphClass())
            ->where('notifiable_id', $staff->getKey())
            ->where('emailed_at', '>', now()->subMinutes(config()->integer('northname.staff_mail.every_minutes')))
            ->exists();
    }
}
