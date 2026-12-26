<?php

namespace Northname\EppWorker;

/**
 * The EPP account settings server sends in every heartbeat (Admin → Settings → Registries). Not secret: the password
 * arrives separately, sealed.
 */
final readonly class EppSettings
{
    public function __construct(
        public string $host,
        public int $port,
        public string $username,
        public string $environment,
    ) {}

    /**
     * @param  mixed  $epp  The heartbeat answer's `epp` value: null while staff haven't filled the settings in
     */
    public static function fromHeartbeat(mixed $epp): ?self
    {
        if (! is_array($epp)) {
            return null;
        }

        $host = $epp['host'] ?? null;
        $port = $epp['port'] ?? null;
        $username = $epp['username'] ?? null;
        $environment = $epp['environment'] ?? null;

        if (! is_string($host) || $host === '' || ! is_int($port) || $port < 1 || $port > 65535 || ! is_string($username) || $username === '' || ! in_array($environment, ['test', 'production'], true)) {
            return null;
        }

        // A hostname or address only: the value goes straight into a tls:// URL.
        if (preg_match('/^[A-Za-z0-9.-]{1,253}$/', $host) !== 1) {
            return null;
        }

        return new self(strtolower($host), $port, $username, $environment);
    }

    public function equals(?self $other): bool
    {
        return $other !== null
            && $this->host === $other->host
            && $this->port === $other->port
            && $this->username === $other->username
            && $this->environment === $other->environment;
    }
}
