<?php

namespace App\Registry;

use RuntimeException;
use Throwable;

/**
 * The only exception a RegistryBackend throws, whether the registry said no or the work has been handed to a person
 * (`waiting`). The message is stored on the operation and shown to staff, so it must never contain credentials,
 * auth codes or full request URLs (Dynadot puts its API key in the query string).
 */
final class RegistryError extends RuntimeException
{
    public const DOMAIN_NOT_AVAILABLE = 'domain_not_available';

    public const OBJECT_NOT_FOUND = 'object_not_found';

    public const AUTH_CODE_INVALID = 'auth_code_invalid';

    public const MISSING_AUTH_CODE = 'missing_auth_code';

    /** The key for a change of holder is wrong or too old (P66). */
    public const HOLDER_KEY_INVALID = 'holder_key_invalid';

    public const MISSING_CONTACT = 'missing_contact';

    public const MISSING_SETTING = 'missing_setting';

    public const INVALID_REQUEST = 'invalid_request';

    public const CONNECTION_FAILED = 'connection_failed';

    public const RATE_LIMITED = 'rate_limited';

    public const BACKEND_NOT_AVAILABLE = 'backend_not_available';

    public const UNEXPECTED = 'unexpected_error';

    public const MANUAL_TASK_OPEN = 'manual_task_open';

    public const NOT_SUPPORTED = 'not_supported';

    private function __construct(
        public readonly RegistryErrorKind $kind,
        public readonly string $errorCode,
        string $message,
        public readonly ?int $retryAfterSeconds = null,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    public static function retryable(string $errorCode, string $message, ?int $retryAfterSeconds = null, ?Throwable $previous = null): self
    {
        return new self(RegistryErrorKind::Retryable, $errorCode, $message, $retryAfterSeconds, $previous);
    }

    public static function permanent(string $errorCode, string $message, ?Throwable $previous = null): self
    {
        return new self(RegistryErrorKind::Permanent, $errorCode, $message, previous: $previous);
    }

    public static function needsHuman(string $errorCode, string $message, ?Throwable $previous = null): self
    {
        return new self(RegistryErrorKind::NeedsHuman, $errorCode, $message, previous: $previous);
    }

    /**
     * The operation is now with a person and waits for their result. Nothing has gone wrong.
     */
    public static function waiting(string $errorCode, string $message): self
    {
        return new self(RegistryErrorKind::Waiting, $errorCode, $message);
    }

    public function isNotFound(): bool
    {
        return $this->errorCode === self::OBJECT_NOT_FOUND;
    }
}
