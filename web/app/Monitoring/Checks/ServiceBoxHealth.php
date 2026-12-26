<?php

namespace App\Monitoring\Checks;

use App\MailForwarding\ForwardLog;
use App\Models\ServiceBoxStatus;
use App\Monitoring\BaseCheck;
use App\Monitoring\CheckResult;
use App\ServiceBox\BoxConfiguration;
use App\ServiceBox\ServiceBox;
use App\Settings\Groups\ForwardingSettings;
use Carbon\CarbonImmutable;

/**
 * The service box (P60): it calls, runs on the latest configuration, and its web server and mail work. When it is down,
 * forwarded sites and incoming mail are down with it; the shop itself isn't.
 */
class ServiceBoxHealth extends BaseCheck
{
    public function key(): string
    {
        return 'service_box';
    }

    public function label(): string
    {
        return 'Service box';
    }

    public function applies(): bool
    {
        return ServiceBox::inUse();
    }

    public function serverWide(): bool
    {
        return true;
    }

    public function confirmMinutes(): int
    {
        return 5;
    }

    public function run(): CheckResult
    {
        $status = ServiceBoxStatus::current();

        if ($status?->last_seen_at === null) {
            return CheckResult::warning('The service box has never called (infra/scripts/15-service-box.sh and 16-service-box-link.sh).');
        }

        if (! $status->isOnline()) {
            return CheckResult::failing('No word from the service box since '.$status->last_seen_at->copy()->utc()->format('Y-m-d H:i').' UTC: the box, its tunnel or its timer (northname-box.timer) is down, and forwarded sites and incoming mail with it.');
        }

        if ($status->error !== null) {
            return CheckResult::failing('The service box keeps its old configuration, because the new one doesn’t work: '.$status->error);
        }

        $down = [...array_keys(array_filter($status->services ?? [], fn (bool $runs): bool => ! $runs)), ...($status->failed_units ?? [])];

        if ($down !== []) {
            return CheckResult::failing('Not running on the service box: '.implode(', ', array_unique($down)).'.');
        }

        if (($status->disk_free_percent ?? 100) < config()->integer('northname.monitoring.disk_failing_percent')) {
            return CheckResult::failing("The service box has {$status->disk_free_percent} % of its disk left.");
        }

        $late = $status->mail_late ?? 0;
        $said = $status->mail_late_reason === null ? '' : ' The last answer was: '.$status->mail_late_reason;

        if ($late >= config()->integer('northname.service_box.late_messages')) {
            return CheckResult::failing("{$late} messages have waited on the service box for over an hour, so forwarded mail isn’t leaving.{$said}");
        }

        return $this->certificates($status) ?? $this->mail($late, $said) ?? CheckResult::ok(sprintf(
            'Called %s, configuration %s, %d certificate(s), %d message(s) waiting to leave.',
            $status->last_seen_at->diffForHumans(),
            $status->isCurrent() ? 'up to date' : 'on its way',
            $status->certificates_working ?? count($status->certificates ?? []),
            $status->mail_queue ?? 0,
        ));
    }

    /**
     * What staff should know about forwarded mail (P62), though nothing is broken.
     */
    private function mail(int $late, string $said): ?CheckResult
    {
        $most = app(ForwardingSettings::class)->messagesTotal();

        return match (true) {
            ForwardLog::allToday() >= $most => CheckResult::warning("The day’s {$most} forwarded messages are used up, and senders are asked to come back tomorrow (Settings → Email forwarding)."),
            $late > 0 => CheckResult::warning("{$late} message(s) have waited on the service box for over an hour.{$said}"),
            default => null,
        };
    }

    /**
     * The box's own names must have working certificates. A customer's name without one is only a remark: mostly it
     * doesn't point at the box yet.
     */
    private function certificates(ServiceBoxStatus $status): ?CheckResult
    {
        $soon = now()->addDays(config()->integer('northname.service_box.certificate_days'));
        $own = array_values(BoxConfiguration::ownHosts());
        $others = 0;

        foreach ($status->certificates ?? [] as $certificate) {
            $expires = isset($certificate['expires_at']) ? CarbonImmutable::parse($certificate['expires_at']) : null;
            $works = $expires !== null && $expires->gt($soon);

            if ($works) {
                continue;
            }

            if (! in_array($certificate['host'], $own, true)) {
                $others += (int) ($certificate['state'] === 'failed');

                continue;
            }

            return CheckResult::failing($expires === null
                ? "{$certificate['host']} has no certificate: ".($certificate['error'] ?? 'it was not asked for yet').'.'
                : "The certificate of {$certificate['host']} ends on {$expires->format('Y-m-d')} and isn’t being renewed: ".($certificate['error'] ?? 'no reason given').'.');
        }

        return $others === 0 ? null : CheckResult::warning("{$others} customer name(s) could not get a certificate (System → Service box).");
    }
}
