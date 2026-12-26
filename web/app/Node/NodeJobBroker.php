<?php

namespace App\Node;

use App\Enums\NodeJobKind;
use App\Enums\NodeJobStatus;
use App\Models\NodeJob;
use App\Models\NodeStatus;
use App\Registry\Node\NodeWire;
use App\Settings\Groups\RegistrySettings;
use App\Settings\MissingSettingException;
use App\Support\Audit;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The server side of the node job protocol: creating jobs, leasing them to the worker (visibility timeout), taking
 * results, and recording heartbeats.
 */
class NodeJobBroker
{
    public function __construct(
        private readonly Sleeper $sleeper,
        private readonly NodeAlerts $alerts,
        private readonly RegistrySettings $registrySettings,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     */
    public function create(
        NodeJobKind $kind,
        string $command,
        array $payload,
        ?string $reference,
        int $timeoutSeconds,
        int $priority = 0,
        ?string $expectedFingerprint = null,
    ): NodeJob {
        return NodeJob::create([
            'kind' => $kind,
            'command' => $command,
            'reference' => $reference === null ? null : Str::limit($reference, 250),
            'priority' => $priority,
            'status' => NodeJobStatus::Pending,
            'payload' => $payload,
            'expected_fingerprint' => $expectedFingerprint,
            'deadline_at' => now()->addSeconds($timeoutSeconds),
        ]);
    }

    /**
     * @param  array<string, mixed>  $data  Validated heartbeat
     * @return array<string, mixed>
     */
    public function heartbeat(array $data): array
    {
        $status = NodeStatus::query()->firstOrNew(['node' => NodeStatus::NODE]);
        $wasAlerted = $status->getAttribute('offline_alerted_at') !== null;
        $previousKey = $status->config_public_key;
        $epp = is_array($data['epp'] ?? null) ? $data['epp'] : [];
        $newKey = is_string($data['config_public_key'] ?? null) ? $data['config_public_key'] : null;

        $status->fill([
            'last_heartbeat_at' => now(),
            'worker_version' => is_string($data['worker_version'] ?? null) ? $data['worker_version'] : null,
            'environment' => is_string($data['environment'] ?? null) ? $data['environment'] : null,
            'epp_connected' => (bool) ($epp['connected'] ?? false),
            'epp_error' => is_string($epp['error'] ?? null) ? Str::limit($epp['error'], 250) : null,
            'config_public_key' => $newKey ?? $previousKey,
            'offline_alerted_at' => null,
        ]);

        if ($previousKey !== null && $newKey !== null && $previousKey !== $newKey) {
            // A new key means a new worker install: secrets sealed for the old key are gone and must be sent again.
            $status->setAttribute('secrets', null);
            Audit::record('node.config_key_changed', null, ['previous' => substr($previousKey, 0, 8), 'new' => substr($newKey, 0, 8)]);
            $this->alerts->keyChanged();
        }

        $status->save();

        if ($wasAlerted) {
            Audit::record('node.back_online');
            $this->alerts->backOnline();
        }

        return [
            'server_time' => now()->toIso8601String(),
            'epp' => $this->eppConfig(),
            'pending_jobs' => NodeJob::query()->where('status', NodeJobStatus::Pending->value)->count(),
        ];
    }

    /**
     * Lease up to $max jobs, waiting up to $waitSeconds for work to appear (long poll).
     *
     * @return list<array<string, mixed>>
     */
    public function lease(int $max, int $waitSeconds): array
    {
        $interval = config()->integer('northname.node_api.poll_interval_ms');
        $rounds = max(1, intdiv($waitSeconds * 1000, max(1, $interval)));
        $jobs = [];

        for ($round = 1; $round <= $rounds; $round++) {
            $jobs = $this->leaseNow($max);

            if ($jobs !== [] || $round === $rounds) {
                break;
            }

            $this->sleeper->sleep($interval);
        }

        return $jobs;
    }

    /**
     * @param  array<string, mixed>  $data  Validated result
     * @return 'accepted'|'duplicate'|'not_found'|'lease_lost'
     */
    public function complete(string $uuid, array $data): string
    {
        return DB::transaction(function () use ($uuid, $data): string {
            $job = NodeJob::query()->where('uuid', $uuid)->lockForUpdate()->first();

            if ($job === null) {
                return 'not_found';
            }

            if ($job->lease_token === null || ! hash_equals($job->lease_token, (string) ($data['lease_token'] ?? ''))) {
                return 'lease_lost';
            }

            if ($job->status === NodeJobStatus::Completed || $job->status === NodeJobStatus::Failed) {
                return 'duplicate';
            }

            // Expired jobs still take a late result from their lease holder: it shows what really happened.
            if ($job->status !== NodeJobStatus::Leased && $job->status !== NodeJobStatus::Expired) {
                return 'lease_lost';
            }

            $succeeded = ($data['status'] ?? null) === 'succeeded';
            $error = is_array($data['error'] ?? null) ? $data['error'] : [];
            $result = is_array($data['result'] ?? null) ? $data['result'] : [];

            $job->update([
                'status' => $succeeded ? NodeJobStatus::Completed : NodeJobStatus::Failed,
                'result' => $succeeded ? $result : ['retry_after' => is_int($error['retry_after'] ?? null) ? $error['retry_after'] : null],
                'error_kind' => $succeeded ? null : (is_string($error['kind'] ?? null) ? $error['kind'] : 'retryable'),
                'error_code' => $succeeded ? null : Str::limit((string) ($error['code'] ?? 'node_error'), 50, ''),
                'error_message' => $succeeded ? null : Str::limit((string) ($error['message'] ?? ''), 1000),
                'leased_until' => null,
                'completed_at' => now(),
            ]);

            if ($job->kind === NodeJobKind::Config) {
                $this->applyConfigResult($job, $succeeded, $result);
            }

            return 'accepted';
        });
    }

    /**
     * Jobs nobody took before their deadline expire. A lease that ran out is handed out again only for read-only
     * commands: repeating a create or renew at the registry could register or renew twice.
     */
    public function expireOverdue(): int
    {
        $now = now();

        $expired = NodeJob::query()
            ->where('status', NodeJobStatus::Pending->value)
            ->where('deadline_at', '<', $now)
            ->update(['status' => NodeJobStatus::Expired->value, 'error_code' => 'not_picked_up', 'payload' => null]);

        $timedOut = NodeJob::query()
            ->where('status', NodeJobStatus::Leased->value)
            ->where('leased_until', '<', $now)
            ->get();

        foreach ($timedOut as $job) {
            $deadline = $job->getAttribute('deadline_at');
            $retry = in_array($job->command, NodeWire::READ_ONLY_COMMANDS, true)
                && $job->attempts < config()->integer('northname.node_api.max_lease_attempts')
                && (! $deadline instanceof CarbonInterface || $deadline->isFuture());

            if ($retry) {
                $job->update(['status' => NodeJobStatus::Pending, 'lease_token' => null, 'leased_until' => null]);

                continue;
            }

            // The lease token is kept, so a late result from the worker is still recorded.
            $job->update([
                'status' => NodeJobStatus::Expired,
                'error_code' => 'lease_timeout',
                'error_message' => 'The worker did not report a result before its lease ran out.',
                'payload' => null,
                'leased_until' => null,
            ]);
            $expired++;
        }

        return $expired;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function leaseNow(int $max): array
    {
        $this->expireOverdue();

        return DB::transaction(function () use ($max): array {
            $jobs = NodeJob::query()
                ->where('status', NodeJobStatus::Pending->value)
                ->orderByDesc('priority')
                ->orderBy('id')
                ->limit($max)
                ->lockForUpdate()
                ->get();

            $leased = [];

            foreach ($jobs as $job) {
                $token = bin2hex(random_bytes(32));
                $leasedUntil = now()->addSeconds(config()->integer('northname.node_api.lease_seconds'));
                $deadline = $job->getAttribute('deadline_at');

                $job->update([
                    'status' => NodeJobStatus::Leased,
                    'attempts' => $job->attempts + 1,
                    'lease_token' => $token,
                    'leased_until' => $leasedUntil,
                ]);

                $payload = $job->getAttribute('payload');

                $leased[] = [
                    'id' => $job->uuid,
                    'kind' => $job->kind->value,
                    'command' => $job->command,
                    'payload' => is_array($payload) ? $payload : [],
                    'lease_token' => $token,
                    'lease_expires_at' => $leasedUntil->toIso8601String(),
                    'deadline_at' => $deadline instanceof CarbonInterface ? $deadline->toIso8601String() : null,
                ];
            }

            return $leased;
        });
    }

    /**
     * @param  array<array-key, mixed>  $result
     */
    private function applyConfigResult(NodeJob $job, bool $succeeded, array $result): void
    {
        $key = (string) $job->reference;
        $fingerprint = is_string($result['fingerprint'] ?? null) ? $result['fingerprint'] : '';

        if (! $succeeded) {
            Audit::record('node.secret_failed', null, ['key' => $key, 'code' => $job->error_code]);
        } elseif ($job->expected_fingerprint === null || ! hash_equals($job->expected_fingerprint, $fingerprint)) {
            $job->update([
                'status' => NodeJobStatus::Failed,
                'error_kind' => 'needs_human',
                'error_code' => 'fingerprint_mismatch',
                'error_message' => 'The worker confirmed a different value than the one sent.',
            ]);
            Audit::record('node.secret_failed', null, ['key' => $key, 'code' => 'fingerprint_mismatch']);
        } else {
            $status = NodeStatus::query()->firstOrNew(['node' => NodeStatus::NODE]);
            $secrets = $status->getAttribute('secrets');
            $secrets = is_array($secrets) ? $secrets : [];
            $secrets[$key] = ['fingerprint' => $fingerprint, 'applied_at' => now()->toIso8601String()];
            $status->setAttribute('secrets', $secrets);
            $status->save();
            Audit::record('node.secret_applied', null, ['key' => $key]);
        }

        // The sealed secret and the confirmation are not needed any more.
        $job->update(['payload' => null, 'result' => null]);
    }

    /**
     * Non-secret EPP connection settings for the worker, or null while they're incomplete.
     *
     * @return array<string, mixed>|null
     */
    private function eppConfig(): ?array
    {
        try {
            return [
                'host' => $this->registrySettings->fiEppHost(),
                'port' => $this->registrySettings->fiEppPort(),
                'registrar_id' => $this->registrySettings->fiEppRegistrarId(),
                'username' => $this->registrySettings->fiEppUsername(),
                'environment' => $this->registrySettings->fiEppSandbox() ? 'test' : 'production',
            ];
        } catch (MissingSettingException) {
            return null;
        }
    }
}
