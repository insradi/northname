<?php

namespace App\Monitoring;

use App\Enums\MonitorStatus;

/**
 * What a check found (P04): its status and one sentence for staff. Never a secret or a customer's data.
 */
final readonly class CheckResult
{
    public function __construct(
        public MonitorStatus $status,
        public string $message,
    ) {}

    public static function ok(string $message): self
    {
        return new self(MonitorStatus::Ok, $message);
    }

    public static function warning(string $message): self
    {
        return new self(MonitorStatus::Warning, $message);
    }

    public static function failing(string $message): self
    {
        return new self(MonitorStatus::Failing, $message);
    }

    public static function unknown(string $message): self
    {
        return new self(MonitorStatus::Unknown, $message);
    }
}
