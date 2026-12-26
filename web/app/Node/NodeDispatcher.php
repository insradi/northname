<?php

namespace App\Node;

use App\Enums\NodeJobKind;
use App\Enums\NodeJobStatus;
use App\Models\NodeJob;
use App\Models\NodeStatus;
use App\Registry\RegistryError;
use App\Settings\Groups\RegistrySettings;

/**
 * Runs one EPP command on node and waits for its result. Used by FiEppBackend inside a RegistryOperation job, so every
 * problem becomes a RegistryError the pipeline knows how to handle.
 */
class NodeDispatcher
{
    public const NODE_OFFLINE = 'node_offline';

    public const NODE_TIMEOUT = 'node_timeout';

    public const ENVIRONMENT_MISMATCH = 'node_environment_mismatch';

    public const EPP_NOT_CONNECTED = 'epp_not_connected';

    public function __construct(
        private readonly NodeJobBroker $broker,
        private readonly Sleeper $sleeper,
        private readonly RegistrySettings $settings,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     * @return array<array-key, mixed>
     */
    public function call(string $command, array $payload, ?string $reference, int $timeoutSeconds, int $priority = 0): array
    {
        $this->ensureReady();

        $job = $this->broker->create(NodeJobKind::Epp, $command, $payload, $reference, $timeoutSeconds, $priority);
        $interval = config()->integer('northname.node_api.poll_interval_ms');
        $rounds = max(1, intdiv($timeoutSeconds * 1000, max(1, $interval)));

        for ($round = 0; $round < $rounds; $round++) {
            $this->sleeper->sleep($interval);
            $job->refresh();

            if ($job->status === NodeJobStatus::Completed || $job->status === NodeJobStatus::Failed) {
                return $this->collect($job);
            }

            if ($job->status === NodeJobStatus::Expired) {
                break;
            }
        }

        // A job nobody took is withdrawn. One that is running may still finish; the pipeline's next attempt asks the
        // registry before repeating a change.
        NodeJob::query()
            ->whereKey($job->id)
            ->where('status', NodeJobStatus::Pending->value)
            ->update(['status' => NodeJobStatus::Expired->value, 'error_code' => 'not_picked_up', 'payload' => null]);

        throw RegistryError::retryable(self::NODE_TIMEOUT, "The EPP worker on node did not finish {$command} within {$timeoutSeconds} s.");
    }

    private function ensureReady(): void
    {
        $status = NodeStatus::current();
        $minutes = config()->integer('northname.node_api.heartbeat_stale_minutes');

        if ($status === null || ! $status->isOnline()) {
            throw RegistryError::retryable(self::NODE_OFFLINE, "The EPP worker on node has not sent a heartbeat in the last {$minutes} minutes.", 300);
        }

        $expected = $this->settings->fiEppSandbox() ? 'test' : 'production';

        if ($status->environment !== $expected) {
            $reported = $status->environment ?? 'no';
            throw RegistryError::needsHuman(
                self::ENVIRONMENT_MISMATCH,
                "The EPP worker on node reports the {$reported} environment, but Settings → Registries expects {$expected}.",
            );
        }

        if (! $status->epp_connected) {
            $detail = $status->epp_error !== null ? ": {$status->epp_error}" : '.';
            throw RegistryError::retryable(self::EPP_NOT_CONNECTED, 'The EPP worker on node is not connected to Traficom'.$detail, 120);
        }
    }

    /**
     * @return array<array-key, mixed>
     */
    private function collect(NodeJob $job): array
    {
        $result = $job->getAttribute('result');
        $result = is_array($result) ? $result : [];

        // Payloads can hold contact data and auth codes, results auth codes: remove both once read.
        NodeJob::query()->whereKey($job->id)->update(['payload' => null, 'result' => null]);

        if ($job->status === NodeJobStatus::Completed) {
            return $result;
        }

        $code = $job->error_code ?? 'node_error';
        $message = $job->error_message ?? 'The EPP worker on node reported an error.';

        throw match ($job->error_kind) {
            'permanent' => RegistryError::permanent($code, $message),
            'needs_human' => RegistryError::needsHuman($code, $message),
            default => RegistryError::retryable($code, $message, is_int($result['retry_after'] ?? null) ? $result['retry_after'] : null),
        };
    }
}
