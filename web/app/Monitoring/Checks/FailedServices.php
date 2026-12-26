<?php

namespace App\Monitoring\Checks;

use App\Monitoring\BaseCheck;
use App\Monitoring\CheckResult;
use App\Monitoring\ServerFacts;

/**
 * Services on server that systemd reports as failed (P04), as root sees them (ServerFacts): a timer that stopped
 * renewing certificates, a Horizon or scheduler unit, PowerDNS, MariaDB.
 */
class FailedServices extends BaseCheck
{
    public function __construct(private readonly ServerFacts $facts) {}

    public function key(): string
    {
        return 'services';
    }

    public function label(): string
    {
        return 'Services on server';
    }

    public function serverWide(): bool
    {
        return true;
    }

    public function confirmMinutes(): int
    {
        return 10;
    }

    public function run(): CheckResult
    {
        $facts = $this->facts->fresh();

        if (is_string($facts)) {
            return CheckResult::unknown($facts);
        }

        if ($facts['failed_units'] !== []) {
            return CheckResult::failing('Failed: '.implode(', ', $facts['failed_units']).' (systemctl status <unit>, journalctl -u <unit>).');
        }

        return CheckResult::ok('No failed systemd units.');
    }
}
