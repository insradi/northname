<?php

namespace App\Privacy\Rules;

use App\Models\MailLog;
use App\Models\UndeliverableEmail;
use App\Privacy\Period;
use App\Privacy\RetentionRule;
use Carbon\CarbonImmutable;

/**
 * The mail log (P44: one row per email, never the text) and the addresses found not to receive email.
 */
final class EmailRecords implements RetentionRule
{
    public function key(): string
    {
        return 'email_records';
    }

    public function data(): string
    {
        return __('The record of each email we send you (the address, the subject, when, and whether it arrived, never the text), and addresses we found don’t receive email');
    }

    public function period(): string
    {
        return Period::years($this->years());
    }

    public function reason(): string
    {
        return __('Proof of the renewal reminders and other notices the rules require, and an answer when you ask whether we emailed you.');
    }

    public function apply(CarbonImmutable $now): int
    {
        $before = $now->subYears($this->years());

        return MailLog::query()->where('created_at', '<', $before)->delete()
            + UndeliverableEmail::query()->where('last_seen_at', '<', $before)->delete();
    }

    private function years(): int
    {
        return config()->integer('northname.retention.email_record_years');
    }
}
