<?php

namespace App\Privacy\Rules;

use App\Enums\AbuseReportStatus;
use App\Models\AbuseReport;
use App\Privacy\Period;
use App\Privacy\RetentionRule;
use Carbon\CarbonImmutable;

/**
 * Closed abuse reports and requests for registration data (P48, P53), with the reporter's details: ICANN has
 * registrars keep the records of abuse reports for two years (RAA 3.18.3).
 */
final class AbuseReports implements RetentionRule
{
    public function key(): string
    {
        return 'abuse_reports';
    }

    public function data(): string
    {
        return __('Abuse reports and requests for registration data, with the name and contact details of whoever sent them');
    }

    public function period(): string
    {
        return __(':period after the report is closed', ['period' => Period::years($this->years())]);
    }

    public function reason(): string
    {
        return __('ICANN asks registrars to keep them for two years.');
    }

    public function apply(CarbonImmutable $now): int
    {
        return AbuseReport::query()
            ->where('status', AbuseReportStatus::Closed->value)
            ->where('closed_at', '<', $now->subYears($this->years()))
            ->delete();
    }

    private function years(): int
    {
        return config()->integer('northname.retention.abuse_report_years');
    }
}
