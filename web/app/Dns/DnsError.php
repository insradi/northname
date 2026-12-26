<?php

namespace App\Dns;

use RuntimeException;

/**
 * Something a DNS provider (P41) could not do. The message is for staff: it may name the zone and quote the
 * provider's own error text, never the API key or a request carrying it. Customers never see it.
 */
final class DnsError extends RuntimeException
{
    /** The zone exists at the provider but belongs to someone else (another environment, or made by hand). */
    public const ZONE_TAKEN = 'zone_taken';

    /** The shop's own zones (its domain, the catalog) are never touched by the app. */
    public const RESERVED = 'reserved';

    /** The provider isn't connected yet (the Bunny DNS stub). */
    public const NOT_SUPPORTED = 'not_supported';

    public const NOT_CONFIGURED = 'not_configured';

    public const UNREACHABLE = 'unreachable';

    public const REJECTED = 'rejected';

    public const NO_ZONE = 'no_zone';

    private function __construct(public readonly string $errorCode, string $message, public readonly bool $retryable)
    {
        parent::__construct($message);
    }

    /**
     * Worth trying again later: the provider didn't answer, or answered with a server error.
     */
    public static function retryable(string $errorCode, string $message): self
    {
        return new self($errorCode, $message, true);
    }

    /**
     * Trying again won't help until a person looks.
     */
    public static function permanent(string $errorCode, string $message): self
    {
        return new self($errorCode, $message, false);
    }
}
