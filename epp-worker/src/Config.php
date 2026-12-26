<?php

namespace Northname\EppWorker;

use InvalidArgumentException;

/**
 * The worker's own settings, from a KEY=VALUE file that only the `epp` user can read (it holds the node API secret).
 * Everything about the EPP account except the password comes from server in the heartbeat; the password arrives
 * sealed and is kept in the state directory (node protocol §8).
 *
 * One file per instance: /etc/northname/epp-worker/staging.env (Traficom test) and production.env.
 */
final readonly class Config
{
    /**
     * @param  list<string>  $allowedHosts  EPP hosts this instance may connect to (EPP_ALLOWED_HOSTS); empty means any
     */
    public function __construct(
        public string $instance,
        public string $nodeApiUrl,
        public string $nodeApiSecret,
        public string $environment,
        public string $clientCert,
        public string $clientKey,
        public string $stateDir,
        public ?string $caFile = null,
        public array $allowedHosts = [],
        public int $heartbeatSeconds = 30,
        public int $leaseWaitSeconds = 20,
        public int $httpTimeoutSeconds = 45,
        public int $eppTimeoutSeconds = 30,
        public int $eppMessagesPerMinute = 25,
        public int $eppKeepaliveSeconds = 120,
        public int $eppSessionMaxSeconds = 144000,
        public int $pollSeconds = 300,
    ) {
        if (preg_match('/^[0-9a-f]{64}$/', $nodeApiSecret) !== 1) {
            throw new InvalidArgumentException('NODE_API_SECRET must be 64 hex characters.');
        }

        if (! in_array($environment, ['test', 'production'], true)) {
            throw new InvalidArgumentException('EPP_ENVIRONMENT must be test or production.');
        }

        if (! str_starts_with($nodeApiUrl, 'http://') && ! str_starts_with($nodeApiUrl, 'https://')) {
            throw new InvalidArgumentException('NODE_API_URL must be an http(s) URL.');
        }

        if ($heartbeatSeconds < 5 || $leaseWaitSeconds < 0 || $leaseWaitSeconds > 25 || $eppMessagesPerMinute < 1) {
            throw new InvalidArgumentException('Timing settings are out of range.');
        }
    }

    public static function fromFile(string $path, bool $checkPermissions = true): self
    {
        if (! is_file($path) || ! is_readable($path)) {
            throw new InvalidArgumentException("Config file {$path} is missing or not readable.");
        }

        // The file holds the node API secret: refuse to run with it readable by anyone but its owner.
        if ($checkPermissions && ((fileperms($path) & 0077) !== 0)) {
            throw new InvalidArgumentException("Config file {$path} must not be readable by group or others (chmod 600).");
        }

        $values = [];

        foreach (file($path, FILE_IGNORE_NEW_LINES) ?: [] as $line) {
            $line = trim($line);

            if ($line === '' || str_starts_with($line, '#') || ! str_contains($line, '=')) {
                continue;
            }

            [$key, $value] = explode('=', $line, 2);
            $values[trim($key)] = trim(trim($value), '"\'');
        }

        return self::fromArray($values, basename($path, '.env'));
    }

    /**
     * @param  array<string, string>  $values
     */
    public static function fromArray(array $values, string $instance = 'test'): self
    {
        $required = static function (string $key) use ($values): string {
            $value = $values[$key] ?? '';

            if ($value === '') {
                throw new InvalidArgumentException("{$key} is missing from the config.");
            }

            return $value;
        };

        $int = static fn (string $key, int $default): int => isset($values[$key]) && $values[$key] !== '' ? (int) $values[$key] : $default;

        return new self(
            instance: $instance,
            nodeApiUrl: rtrim($required('NODE_API_URL'), '/').'/',
            nodeApiSecret: strtolower($required('NODE_API_SECRET')),
            environment: $required('EPP_ENVIRONMENT'),
            clientCert: $required('EPP_CLIENT_CERT'),
            clientKey: $required('EPP_CLIENT_KEY'),
            stateDir: rtrim($required('STATE_DIR'), '/'),
            caFile: ($values['EPP_CA_FILE'] ?? '') !== '' ? $values['EPP_CA_FILE'] : null,
            allowedHosts: array_values(array_filter(array_map(fn (string $host): string => strtolower(trim($host)), explode(',', $values['EPP_ALLOWED_HOSTS'] ?? '')))),
            heartbeatSeconds: $int('HEARTBEAT_SECONDS', 30),
            leaseWaitSeconds: $int('LEASE_WAIT_SECONDS', 20),
            httpTimeoutSeconds: $int('NODE_HTTP_TIMEOUT_SECONDS', 45),
            eppTimeoutSeconds: $int('EPP_TIMEOUT_SECONDS', 30),
            eppMessagesPerMinute: $int('EPP_MESSAGES_PER_MINUTE', 25),
            // Traficom documents a 30-minute idle cut, but its test registry dropped a quiet connection after about
            // five minutes (2026-09-16).
            eppKeepaliveSeconds: $int('EPP_KEEPALIVE_SECONDS', 120),
            eppSessionMaxSeconds: $int('EPP_SESSION_MAX_SECONDS', 144000),
            pollSeconds: $int('EPP_POLL_SECONDS', 300),
        );
    }
}
