<?php

namespace App\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * What the EPP worker on node last reported in its heartbeat. One row per node (only "node" today).
 *
 * @property string $node
 * @property ?string $worker_version
 * @property ?string $environment
 * @property bool $epp_connected
 * @property ?string $epp_error
 * @property ?string $config_public_key
 */
#[Fillable([
    'node', 'last_heartbeat_at', 'worker_version', 'environment', 'epp_connected', 'epp_error', 'config_public_key',
    'secrets', 'offline_alerted_at',
])]
class NodeStatus extends Model
{
    public const NODE = 'node';

    protected $table = 'node_status';

    public static function current(): ?self
    {
        return static::query()->where('node', self::NODE)->first();
    }

    public function isOnline(): bool
    {
        $at = $this->getAttribute('last_heartbeat_at');

        return $at instanceof CarbonInterface
            && $at->gte(now()->subMinutes(config()->integer('northname.node_api.heartbeat_stale_minutes')));
    }

    /**
     * A secret the worker has confirmed: its salted fingerprint and when it was applied. Never the value.
     *
     * @return array{fingerprint: string, applied_at: string}|null
     */
    public function secret(string $key): ?array
    {
        $secrets = $this->getAttribute('secrets');
        $entry = is_array($secrets) ? ($secrets[$key] ?? null) : null;

        if (! is_array($entry) || ! is_string($entry['fingerprint'] ?? null) || ! is_string($entry['applied_at'] ?? null)) {
            return null;
        }

        return ['fingerprint' => $entry['fingerprint'], 'applied_at' => $entry['applied_at']];
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'last_heartbeat_at' => 'datetime',
            'epp_connected' => 'boolean',
            'secrets' => 'array',
            'offline_alerted_at' => 'datetime',
        ];
    }
}
