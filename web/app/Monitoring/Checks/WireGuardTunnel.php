<?php

namespace App\Monitoring\Checks;

use App\Monitoring\BaseCheck;
use App\Monitoring\CheckResult;
use App\Monitoring\ServerFacts;

/**
 * The WireGuard tunnel to node (P04), by its latest handshake as root sees it (ServerFacts). Node keeps it alive every
 * 25 s, so WireGuard renews the handshake every two minutes; much older means node or the tunnel is down, and with it
 * every .fi registry call.
 */
class WireGuardTunnel extends BaseCheck
{
    public function __construct(private readonly ServerFacts $facts) {}

    public function key(): string
    {
        return 'wireguard';
    }

    public function label(): string
    {
        return 'WireGuard tunnel to node';
    }

    public function applies(): bool
    {
        return config()->boolean('northname.node_api.in_use');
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
        $facts = $this->facts->fresh();

        if (is_string($facts)) {
            return CheckResult::unknown($facts);
        }

        $handshake = $facts['latest_handshake'];

        if ($handshake === null) {
            return CheckResult::failing('Node has never completed a WireGuard handshake since the tunnel came up on server (wg show wg-northname).');
        }

        $age = (int) $handshake->diffInSeconds($facts['written_at'], true);

        if ($age > config()->integer('northname.monitoring.wireguard_handshake_seconds')) {
            return CheckResult::failing('No WireGuard handshake with node since '.$handshake->format('Y-m-d H:i').' UTC ('.intdiv($age, 60).' minutes): node or the tunnel is down.');
        }

        return CheckResult::ok("Latest handshake {$age} s before the last look.");
    }
}
