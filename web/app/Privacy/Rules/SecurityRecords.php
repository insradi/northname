<?php

namespace App\Privacy\Rules;

use App\Enums\AccountRecoveryStatus;
use App\Enums\DelayedChangeStatus;
use App\Enums\TransferAwayStatus;
use App\Models\AccountRecovery;
use App\Models\DelayedChange;
use App\Models\TransferAwayRequest;
use App\Privacy\Period;
use App\Privacy\RetentionRule;
use Carbon\CarbonImmutable;

/**
 * The hijack-protection records (P49): two-factor recoveries with staff's checks, changes that waited for the owners,
 * and requests to move a domain away. Kept a while after they ended, in case someone tried to take something over.
 */
final class SecurityRecords implements RetentionRule
{
    public function key(): string
    {
        return 'security_records';
    }

    public function data(): string
    {
        return __('Two-factor recoveries and our checks, changes that waited for the owners, and requests to move a domain away');
    }

    public function period(): string
    {
        return __(':period after they ended', ['period' => Period::years($this->years())]);
    }

    public function reason(): string
    {
        return __('To look into an attempt to take over an account or a domain.');
    }

    public function apply(CarbonImmutable $now): int
    {
        $before = $now->subYears($this->years());

        return AccountRecovery::query()->where('status', '!=', AccountRecoveryStatus::Waiting->value)->where('updated_at', '<', $before)->delete()
            + DelayedChange::query()->where('status', '!=', DelayedChangeStatus::Waiting->value)->where('updated_at', '<', $before)->delete()
            + TransferAwayRequest::query()
                ->whereNotIn('status', [TransferAwayStatus::Pending->value, TransferAwayStatus::Denying->value])
                ->where('updated_at', '<', $before)
                ->delete();
    }

    private function years(): int
    {
        return config()->integer('northname.retention.security_record_years');
    }
}
