<?php

namespace App\Node;

use App\Enums\NodeJobKind;
use App\Enums\NodeJobStatus;
use App\Models\NodeJob;
use App\Models\NodeStatus;
use App\Models\User;
use App\Support\Audit;
use LogicException;
use SensitiveParameter;

/**
 * Sends a secret (the Traficom EPP password) to the worker without keeping it on server: it is sealed with the
 * worker's X25519 public key (libsodium sealed box), which only the worker's private key can open. The worker confirms
 * with a salted fingerprint, so server can tell the right value arrived without storing anything that reveals it.
 */
class NodeSecretForwarder
{
    public const COMMAND = 'config.set_secret';

    public function __construct(private readonly NodeJobBroker $broker) {}

    /**
     * Why a secret can't be sent right now, or null when it can.
     */
    public function unavailableReason(): ?string
    {
        $status = NodeStatus::current();

        if ($status === null || ! $status->isOnline()) {
            return __('The EPP worker on node is offline (no heartbeat in the last :minutes minutes).', [
                'minutes' => config()->integer('northname.node_api.heartbeat_stale_minutes'),
            ]);
        }

        if ($this->publicKey($status) === null) {
            return __('The EPP worker on node has not published its encryption key yet.');
        }

        return null;
    }

    public function forward(string $key, #[SensitiveParameter] string $value, User $staff): NodeJob
    {
        $status = NodeStatus::current();
        $publicKey = $status === null ? null : $this->publicKey($status);

        if ($publicKey === null) {
            throw new LogicException('The EPP worker on node has no encryption key to seal secrets for.');
        }

        $salt = bin2hex(random_bytes(16));

        $job = $this->broker->create(
            NodeJobKind::Config,
            self::COMMAND,
            ['key' => $key, 'salt' => $salt, 'sealed' => base64_encode(sodium_crypto_box_seal($value, $publicKey))],
            $key,
            600,
            priority: 5,
            expectedFingerprint: self::fingerprint($salt, $value),
        );

        Audit::record('node.secret_forwarded', $staff, ['key' => $key, 'job' => $job->uuid]);

        return $job;
    }

    public function isWaiting(string $key): bool
    {
        return NodeJob::query()
            ->where('kind', NodeJobKind::Config->value)
            ->where('reference', $key)
            ->whereIn('status', [NodeJobStatus::Pending->value, NodeJobStatus::Leased->value])
            ->exists();
    }

    /**
     * First 16 hex characters of sha256(salt + value). With a random salt per send it identifies the value only for
     * someone who already knows it.
     */
    public static function fingerprint(string $salt, #[SensitiveParameter] string $value): string
    {
        return substr(hash('sha256', $salt.$value), 0, 16);
    }

    private function publicKey(NodeStatus $status): ?string
    {
        $key = $status->config_public_key === null ? false : base64_decode($status->config_public_key, true);

        return is_string($key) && strlen($key) === SODIUM_CRYPTO_BOX_PUBLICKEYBYTES ? $key : null;
    }
}
