<?php

namespace App\Monitoring;

use App\Enums\MailStatus;
use App\Enums\MonitorStatus;
use App\Models\MailLog;
use App\Models\MonitorCheck;
use App\Settings\Groups\EmailSettings;
use Carbon\CarbonImmutable;

/**
 * Whether monitoring itself is alive (P56): it ran a few minutes ago, and what it finds reaches somebody. The one thing it can't
 * find out about itself, so whoever looks from outside asks for it (`/up/monitoring`). What the checks have found is told by
 * email, never here.
 */
final class Pulse
{
    public function __construct(private readonly EmailSettings $email) {}

    /**
     * Why nobody would hear of a problem now, or null. In plain letters: a script reads it.
     */
    public function problem(): ?string
    {
        $last = MonitorCheck::query()->max('checked_at');

        if (! is_string($last)) {
            return 'Monitoring has never run here.';
        }

        $last = CarbonImmutable::parse($last, 'UTC');

        if ($last->lt(now()->subMinutes(config()->integer('northname.monitoring.pulse_minutes')))) {
            return "Monitoring stopped: it last ran at {$last->format('Y-m-d H:i')} UTC (the timer northname-schedule, or the database).";
        }

        if ($this->email->alertTo() === []) {
            return 'Monitoring runs, but has nobody to tell (Settings, Email, Monitoring alerts to).';
        }

        if ($this->email->mailer() !== 'smtp') {
            return 'Monitoring runs, but email is only written to the log (Settings, Email, Delivery).';
        }

        if (MonitorCheck::query()->where('key', 'mail')->where('status', MonitorStatus::Failing->value)->exists()) {
            return 'Monitoring runs, but the mail server takes no email.';
        }

        $alert = MailLog::query()->where('notification', MonitoringAlert::class)->latest('id')->first();

        return $alert !== null && in_array($alert->status, [MailStatus::Failed, MailStatus::Bounced], true)
            ? 'Monitoring runs, but its last alert did not arrive (System, Monitoring, Send a test alert).'
            : null;
    }
}
