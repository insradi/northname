<?php

namespace App\Monitoring\Checks;

use App\Monitoring\BaseCheck;
use App\Monitoring\CheckResult;
use App\Monitoring\DiskUsage;
use Illuminate\Support\Number;

/**
 * Free space on server (P04). A full disk stops MariaDB, the queues and the backups' local copy at once.
 */
class DiskSpace extends BaseCheck
{
    public function __construct(private readonly DiskUsage $disks) {}

    public function key(): string
    {
        return 'disk';
    }

    public function label(): string
    {
        return 'Disk space on server';
    }

    public function serverWide(): bool
    {
        return true;
    }

    public function run(): CheckResult
    {
        $failing = [];
        $warning = [];
        $ok = [];
        $unknown = [];

        foreach (config()->array('northname.monitoring.disk_paths') as $path) {
            $path = (string) $path;
            $usage = $this->disks->of($path);

            if ($usage === null) {
                $unknown[] = $path;

                continue;
            }

            $percent = $usage['free'] / $usage['total'] * 100;
            $line = $path.': '.Number::fileSize($usage['free'], maxPrecision: 1).' free of '.Number::fileSize($usage['total']).' ('.(int) floor($percent).' %)';

            if ($percent < config()->integer('northname.monitoring.disk_failing_percent')
                || $usage['free'] < config()->integer('northname.monitoring.disk_failing_gb') * 1024 ** 3) {
                $failing[] = $line;
            } elseif ($percent < config()->integer('northname.monitoring.disk_warning_percent')) {
                $warning[] = $line;
            } else {
                $ok[] = $line;
            }
        }

        return match (true) {
            $failing !== [] => CheckResult::failing('Almost full: '.implode('; ', $failing).'.'),
            $warning !== [] => CheckResult::warning('Getting full: '.implode('; ', $warning).'.'),
            $unknown !== [] => CheckResult::unknown('The system wouldn’t say how full '.implode(', ', $unknown).' is.'),
            default => CheckResult::ok(implode('; ', $ok).'.'),
        };
    }
}
