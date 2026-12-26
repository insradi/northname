<?php

namespace App\Privacy\Rules;

use App\Models\CustomerNoticeDelivery;
use App\Privacy\Period;
use App\Privacy\RetentionRule;
use Carbon\CarbonImmutable;

/**
 * Who was told a notice to every customer (P56), and at which address. The notice itself has nobody's data in it and stays.
 */
final class CustomerNotices implements RetentionRule
{
    public function key(): string
    {
        return 'customer_notices';
    }

    public function data(): string
    {
        return __('Which notices to all our customers we sent you, such as a change of the terms, and to which address');
    }

    public function period(): string
    {
        return Period::years($this->years());
    }

    public function reason(): string
    {
        return __('Proof that we told you in time.');
    }

    public function apply(CarbonImmutable $now): int
    {
        return CustomerNoticeDelivery::query()->where('created_at', '<', $now->subYears($this->years()))->delete();
    }

    private function years(): int
    {
        return config()->integer('northname.retention.notice_record_years');
    }
}
