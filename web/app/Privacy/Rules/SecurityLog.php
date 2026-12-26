<?php

namespace App\Privacy\Rules;

use App\Models\AuditLog;
use App\Privacy\Period;
use App\Privacy\RetentionRule;
use Carbon\CarbonImmutable;

/**
 * The audit log (P11). Append-only for the app; only this rule removes entries past their time, by query.
 */
final class SecurityLog implements RetentionRule
{
    public function key(): string
    {
        return 'security_log';
    }

    public function data(): string
    {
        return __('The security log: sign-ins, changes to domains, the team and billing, and who made them');
    }

    public function period(): string
    {
        return Period::years($this->years());
    }

    public function reason(): string
    {
        return __('To answer questions about a change, and to look into misuse, while claims can still be made.');
    }

    public function apply(CarbonImmutable $now): int
    {
        return AuditLog::query()->where('created_at', '<', $now->subYears($this->years()))->delete();
    }

    private function years(): int
    {
        return config()->integer('northname.retention.audit_log_years');
    }
}
