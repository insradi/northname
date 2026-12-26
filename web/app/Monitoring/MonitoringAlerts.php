<?php

namespace App\Monitoring;

use App\Enums\StaffAbility;
use App\Models\User;
use App\Settings\Groups\EmailSettings;
use App\Support\StaffAccess;
use Carbon\CarbonInterface;
use Filament\Notifications\Notification as AdminNotification;
use Illuminate\Support\Facades\Notification;
use Throwable;

/**
 * Who hears about monitoring (P04): an email to Settings → Email → "Monitoring alerts to", sent at once rather than
 * queued, and a notification in the admin for every owner. A failure to tell is logged and never stops the checks.
 */
class MonitoringAlerts
{
    public function __construct(private readonly EmailSettings $email) {}

    public function failing(Check $check, CheckResult $result, CarbonInterface $since): void
    {
        $this->send(MonitoringAlert::FAILING, $check->label(), $result->message, $since);
    }

    public function stillFailing(Check $check, CheckResult $result, CarbonInterface $since): void
    {
        $this->send(MonitoringAlert::REMINDER, $check->label(), $result->message, $since);
    }

    public function resolved(Check $check, CheckResult $result, CarbonInterface $since): void
    {
        $this->send(MonitoringAlert::RESOLVED, $check->label(), $result->message, $since);
    }

    /**
     * A test, from the monitoring page or `monitor:test-alert`.
     *
     * @return int How many addresses it went to
     */
    public function test(?User $staff): int
    {
        $this->send(MonitoringAlert::TEST, 'Test', $staff === null ? 'Sent with monitor:test-alert.' : 'Sent by '.$staff->name.' from the monitoring page.', null);

        return count($this->email->alertTo());
    }

    private function send(string $kind, string $check, string $message, ?CarbonInterface $since): void
    {
        $addresses = $this->email->alertTo();
        $emailed = [];

        if ($addresses !== []) {
            try {
                Notification::route('mail', $addresses)->notifyNow(new MonitoringAlert($kind, $check, $message, $since?->format('Y-m-d H:i')));
                $emailed = $this->email->mailer() === 'smtp' ? $addresses : [];
            } catch (Throwable $error) {
                report($error);
            }
        }

        $owners = User::query()->where('is_staff', true)->get()->filter(fn (User $user): bool => StaffAccess::allows(StaffAbility::Configure, $user));

        if ($owners->isEmpty()) {
            return;
        }

        $notification = AdminNotification::make()
            ->title(match ($kind) {
                MonitoringAlert::FAILING => 'Problem: '.$check,
                MonitoringAlert::REMINDER => 'Still a problem: '.$check,
                MonitoringAlert::RESOLVED => 'Resolved: '.$check,
                default => 'Test alert',
            })
            ->body($message)
            // Whoever has just had this by email doesn't get it once more with the admin's news (StaffMail).
            ->viewData(['emailed_to' => $emailed]);

        try {
            match ($kind) {
                MonitoringAlert::RESOLVED => $notification->success(),
                MonitoringAlert::TEST => $notification->info(),
                default => $notification->danger(),
            };
            $notification->sendToDatabase($owners);
        } catch (Throwable $error) {
            report($error);
        }
    }
}
