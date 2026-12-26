<?php

namespace App\Monitoring;

use App\Enums\MonitorStatus;
use App\Models\MonitorCheck;
use App\Monitoring\Checks\AppErrors;
use App\Monitoring\Checks\BackupFreshness;
use App\Monitoring\Checks\Certificates;
use App\Monitoring\Checks\DiskSpace;
use App\Monitoring\Checks\EppConnection;
use App\Monitoring\Checks\FailedServices;
use App\Monitoring\Checks\MailDelivery;
use App\Monitoring\Checks\Margins;
use App\Monitoring\Checks\Nameservers;
use App\Monitoring\Checks\NodeHeartbeat;
use App\Monitoring\Checks\Packages;
use App\Monitoring\Checks\QueueWorkers;
use App\Monitoring\Checks\ScheduledWork;
use App\Monitoring\Checks\SeenFromOutside;
use App\Monitoring\Checks\ServiceBoxHealth;
use App\Monitoring\Checks\WatchedNames;
use App\Monitoring\Checks\Websites;
use App\Monitoring\Checks\WireGuardTunnel;
use App\Support\ServerRole;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Throwable;

/**
 * Monitoring (P04), `monitor:check` every five minutes. Runs every check, keeps each latest answer in `monitor_checks`
 * and tells staff (App\Monitoring\MonitoringAlerts): when a failure has lasted its check's confirmation time, again
 * every `northname.monitoring.remind_hours` while it lasts, and when it ends. Warnings and unknowns only show in the
 * admin. Server-wide checks run in the environment that owns the server, the rest in each environment for itself.
 */
class Monitor
{
    /** @var list<class-string<Check>> */
    public const CHECKS = [
        BackupFreshness::class,
        DiskSpace::class,
        FailedServices::class,
        Websites::class,
        AppErrors::class,
        SeenFromOutside::class,
        Nameservers::class,
        Certificates::class,
        WireGuardTunnel::class,
        NodeHeartbeat::class,
        EppConnection::class,
        ServiceBoxHealth::class,
        QueueWorkers::class,
        ScheduledWork::class,
        MailDelivery::class,
        WatchedNames::class,
        Margins::class,
        Packages::class,
    ];

    public function __construct(private readonly MonitoringAlerts $alerts) {}

    /**
     * The checks this environment runs.
     *
     * @return list<Check>
     */
    public static function checks(): array
    {
        $owns = ServerRole::ownsServer();
        $checks = [];

        foreach (self::CHECKS as $class) {
            $check = app($class);

            if ($check->applies() && ($owns || ! $check->serverWide())) {
                $checks[] = $check;
            }
        }

        return $checks;
    }

    /**
     * @return list<array{check: Check, result: CheckResult}>
     */
    public function run(?CarbonInterface $now = null): array
    {
        $now = CarbonImmutable::instance($now ?? now());
        $checks = self::checks();
        $results = [];

        // Rows of checks this environment no longer runs (production took the server over, a check was retired).
        MonitorCheck::query()->whereNotIn('key', array_map(fn (Check $check): string => $check->key(), $checks))->delete();

        foreach ($checks as $check) {
            try {
                $result = $check->run();
            } catch (Throwable $error) {
                report($error);
                $result = CheckResult::unknown('The check itself failed ('.class_basename($error).'), so nothing is known.');
            }

            $this->record($check, $result, $now);
            $results[] = ['check' => $check, 'result' => $result];
        }

        return $results;
    }

    private function record(Check $check, CheckResult $result, CarbonImmutable $now): void
    {
        $state = MonitorCheck::query()->firstOrNew(['key' => $check->key()]);
        // A failure is open from its first failing answer until an OK or a warning.
        $since = $state->failing_since;
        $alerted = $state->alerted_at;

        if ($result->status === MonitorStatus::Failing) {
            $since ??= $now;

            if ($alerted === null && $since->diffInMinutes($now) >= $check->confirmMinutes()) {
                $this->alerts->failing($check, $result, $since);
                $alerted = $now;
            } elseif ($alerted !== null && $alerted->diffInHours($now) >= $check->remindHours()) {
                $this->alerts->stillFailing($check, $result, $since);
                $alerted = $now;
            }
        } elseif ($result->status !== MonitorStatus::Unknown) {
            if ($since !== null && $alerted !== null) {
                $this->alerts->resolved($check, $result, $since);
            }

            $since = null;
            $alerted = null;
        }

        // An unknown answer leaves an open failure open, without reminders: not knowing isn't being fixed.

        $state->fill([
            'status' => $result->status,
            'message' => $result->message,
            'failing_since' => $since,
            'alerted_at' => $alerted,
            'checked_at' => $now,
        ])->save();
    }
}
