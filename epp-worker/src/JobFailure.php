<?php

namespace Northname\EppWorker;

use RuntimeException;

/**
 * Why a job could not be done, in the shape the server expects (docs/node-protocol.md §7). The kind decides what the
 * registry pipeline does next, so it matters more than the message. The message is shown to staff: never
 * credentials, auth codes or EPP XML.
 */
final class JobFailure extends RuntimeException
{
    public const RETRYABLE = 'retryable';

    public const PERMANENT = 'permanent';

    public const NEEDS_HUMAN = 'needs_human';

    private function __construct(
        public readonly string $kind,
        public readonly string $errorCode,
        string $message,
        public readonly ?int $retryAfter = null,
    ) {
        parent::__construct(mb_substr($message, 0, 1000));
    }

    public static function retryable(string $code, string $message, ?int $retryAfter = null): self
    {
        return new self(self::RETRYABLE, $code, $message, $retryAfter);
    }

    public static function permanent(string $code, string $message): self
    {
        return new self(self::PERMANENT, $code, $message);
    }

    public static function needsHuman(string $code, string $message): self
    {
        return new self(self::NEEDS_HUMAN, $code, $message);
    }

    /**
     * @return array{kind: string, code: string, message: string, retry_after: int|null}
     */
    public function toArray(): array
    {
        return [
            'kind' => $this->kind,
            'code' => $this->errorCode,
            'message' => $this->getMessage(),
            'retry_after' => $this->retryAfter,
        ];
    }
}
