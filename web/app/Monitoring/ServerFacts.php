<?php

namespace App\Monitoring;

use Carbon\CarbonImmutable;

/**
 * What only root can see on server (P04), written every minute by `northname-facts` (infra/scripts/22-backups.sh) to
 * `northname.monitoring.facts_file`: the WireGuard tunnel's latest handshake and the systemd units that failed. No
 * secrets in it. A missing, unreadable or old file means nothing is known, never that something is broken.
 */
class ServerFacts
{
    /**
     * @return array{written_at: CarbonImmutable, latest_handshake: ?CarbonImmutable, failed_units: list<string>}|null
     */
    public function read(): ?array
    {
        $path = config()->string('northname.monitoring.facts_file');
        $json = is_readable($path) ? @file_get_contents($path) : false;
        $facts = is_string($json) ? json_decode($json, true) : null;

        if (! is_array($facts) || ! is_int($facts['written_at'] ?? null)) {
            return null;
        }

        $handshake = $facts['wireguard_handshake'] ?? null;
        $listed = $facts['failed_units'] ?? null;
        $units = [];

        foreach (is_array($listed) ? $listed : [] as $unit) {
            if (is_string($unit) && $unit !== '') {
                $units[] = $unit;
            }
        }

        return [
            'written_at' => CarbonImmutable::createFromTimestampUTC($facts['written_at']),
            'latest_handshake' => is_int($handshake) && $handshake > 0 ? CarbonImmutable::createFromTimestampUTC($handshake) : null,
            'failed_units' => $units,
        ];
    }

    /**
     * The facts when they are fresh enough to go by, otherwise why not.
     *
     * @return array{written_at: CarbonImmutable, latest_handshake: ?CarbonImmutable, failed_units: list<string>}|string
     */
    public function fresh(): array|string
    {
        $facts = $this->read();

        if ($facts === null) {
            return 'The server facts file is missing or unreadable: is northname-facts.timer running (infra/scripts/22-backups.sh)?';
        }

        $age = (int) $facts['written_at']->diffInMinutes(now(), true);

        if ($age > config()->integer('northname.monitoring.facts_max_age_minutes')) {
            return "The server facts are {$age} minutes old: is northname-facts.timer running?";
        }

        return $facts;
    }
}
