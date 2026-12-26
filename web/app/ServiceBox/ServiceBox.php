<?php

namespace App\ServiceBox;

use App\MailForwarding\ForwardLog;
use App\Models\ServiceBoxStatus;

/**
 * One call from the service box (P60): what it says about itself and about forwarded mail (P62) is kept, and it gets its
 * configuration when that isn't the one it runs on. The box calls again as soon as it has put a new one in place, so
 * staff see it within the minute.
 */
final class ServiceBox
{
    public function __construct(
        private readonly BoxConfiguration $configuration,
        private readonly ForwardLog $log,
    ) {}

    public static function inUse(): bool
    {
        return config()->boolean('northname.service_box.in_use');
    }

    /**
     * @param  array{agent_version: string, applied_version: ?string, error: ?string, services?: array<string, bool>, certificates?: list<array<string, mixed>>, certificates_wanted?: ?int, certificates_working?: ?int, mail_queue?: ?int, mail_late?: ?int, mail_late_reason?: ?string, failed_units?: list<string>, disk_free_percent?: ?int, mail_events?: list<array{id: string, at: int, route?: ?string, recipient?: ?string, sender_domain?: ?string, verdict: string, detail?: ?string}>}  $report
     * @return array{version: string, bundle: array<string, mixed>|null}
     */
    public function sync(array $report): array
    {
        // Before the configuration: what they tell may pause an address.
        $this->log->store($report['mail_events'] ?? []);
        $bundle = $this->configuration->bundle($report['agent_version']);

        $status = ServiceBoxStatus::current() ?? new ServiceBoxStatus;
        $status->fill([
            'last_seen_at' => now(),
            'agent_version' => $report['agent_version'],
            'applied_version' => $report['applied_version'],
            'wanted_version' => $bundle['version'],
            'error' => $report['error'],
            'services' => $report['services'] ?? [],
            'certificates' => $report['certificates'] ?? [],
            'certificates_wanted' => $report['certificates_wanted'] ?? null,
            'certificates_working' => $report['certificates_working'] ?? null,
            'mail_queue' => $report['mail_queue'] ?? null,
            'mail_late' => $report['mail_late'] ?? null,
            'mail_late_reason' => $report['mail_late_reason'] ?? null,
            'failed_units' => $report['failed_units'] ?? [],
            'disk_free_percent' => $report['disk_free_percent'] ?? null,
        ]);

        if ($report['applied_version'] === $bundle['version'] && $status->isDirty('applied_version')) {
            $status->applied_at = now();
        }

        $status->save();

        return ['version' => $bundle['version'], 'bundle' => $report['applied_version'] === $bundle['version'] ? null : $bundle];
    }
}
