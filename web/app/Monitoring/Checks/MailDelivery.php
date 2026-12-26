<?php

namespace App\Monitoring\Checks;

use App\Demo\Demo;
use App\Enums\MailStatus;
use App\Models\MailLog;
use App\Monitoring\BaseCheck;
use App\Monitoring\CheckResult;
use App\Settings\Groups\EmailSettings;
use Carbon\CarbonInterface;
use Illuminate\Support\Str;

/**
 * Email leaves (P04): delivery is set to SMTP and the mail server takes what is handed to it, by the mail log. Three
 * failures in a row are a failure; when email itself is broken, alerts reach staff only in the admin.
 */
class MailDelivery extends BaseCheck
{
    private const IN_A_ROW = 3;

    public function __construct(private readonly EmailSettings $settings) {}

    public function key(): string
    {
        return 'mail';
    }

    public function label(): string
    {
        return 'Email delivery';
    }

    public function run(): CheckResult
    {
        if (Demo::on()) {
            return CheckResult::ok('A demo sends no email. What it would have sent is in its own mailbox.');
        }

        if ($this->settings->mailer() !== 'smtp') {
            return CheckResult::warning('Settings → Email → Delivery writes email to the log only: nothing is sent, alerts included.');
        }

        $attempts = MailLog::query()
            ->whereNotIn('status', [MailStatus::Held->value, MailStatus::Logged->value])
            ->where('created_at', '>=', now()->subDay())
            ->latest('id')
            ->limit(self::IN_A_ROW)
            ->get();

        if ($attempts->isEmpty()) {
            return CheckResult::ok('Nothing was sent in the last 24 hours.');
        }

        $failed = $attempts->takeWhile(fn (MailLog $log): bool => $log->status === MailStatus::Failed);
        $latest = $attempts->first();
        $error = Str::limit((string) $latest->error, 300);

        if ($failed->count() >= self::IN_A_ROW) {
            return CheckResult::failing("The last {$failed->count()} emails weren’t accepted by the mail server: {$error}");
        }

        if ($failed->isNotEmpty()) {
            return CheckResult::warning("The latest email wasn’t accepted by the mail server: {$error}");
        }

        $at = $latest->getAttribute('created_at');

        return CheckResult::ok('The latest email was accepted'.($at instanceof CarbonInterface ? ' '.$at->diffForHumans() : '').'.');
    }
}
