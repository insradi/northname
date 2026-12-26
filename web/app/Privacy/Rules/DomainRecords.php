<?php

namespace App\Privacy\Rules;

use App\Enums\DomainMoveStatus;
use App\Enums\DriftStatus;
use App\Enums\HolderChangeStatus;
use App\Enums\RegistryOperationStatus;
use App\Models\DataConfirmation;
use App\Models\DomainMove;
use App\Models\HolderChange;
use App\Models\RegistryCheck;
use App\Models\RegistryDrift;
use App\Models\RegistryOperation;
use App\Models\RegistryPollMessage;
use App\Privacy\Period;
use App\Privacy\RetentionRule;
use Carbon\CarbonImmutable;

/**
 * The history of a domain: finished registry operations (with their .ax and OVH tasks), the registries' notices,
 * reconciliation runs and the differences they found, the yearly holder-details checks with what they showed (P53), and
 * who gave it to whom: moves between accounts and changes of holder (P66).
 */
final class DomainRecords implements RetentionRule
{
    public function key(): string
    {
        return 'domain_records';
    }

    public function data(): string
    {
        return __('Records about your domains: the work we did at the registries, the registries’ notices, differences we found, moves between accounts, changes of holder, and the yearly holder-details checks with what they showed');
    }

    public function period(): string
    {
        return Period::years($this->years());
    }

    public function reason(): string
    {
        return __('To answer questions about a domain’s history, and to show that the yearly checks were made (ICANN’s Whois Data Reminder Policy).');
    }

    public function apply(CarbonImmutable $now): int
    {
        $before = $now->subYears($this->years());
        $finished = [RegistryOperationStatus::Succeeded->value, RegistryOperationStatus::Failed->value, RegistryOperationStatus::Cancelled->value];

        return RegistryOperation::query()->whereIn('status', $finished)->where('updated_at', '<', $before)->delete()
            + RegistryDrift::query()->where('status', '!=', DriftStatus::Open->value)->where('updated_at', '<', $before)->delete()
            + RegistryCheck::query()->where('created_at', '<', $before)->delete()
            + RegistryPollMessage::query()->where('received_at', '<', $before)->delete()
            + DataConfirmation::query()->where('sent_at', '<', $before)->delete()
            + DomainMove::query()->where('status', DomainMoveStatus::Accepted->value)->where('ended_at', '<', $before)->delete()
            + HolderChange::query()
                ->whereNotIn('status', array_map(fn (HolderChangeStatus $status): string => $status->value, HolderChangeStatus::OPEN))
                ->where('ended_at', '<', $before)
                ->delete();
    }

    private function years(): int
    {
        return config()->integer('northname.retention.domain_record_years');
    }
}
