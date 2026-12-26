<?php

namespace App\Privacy\Rules;

use App\Enums\BulkRunStatus;
use App\Enums\DomainMoveStatus;
use App\Enums\NodeJobStatus;
use App\Models\BulkRun;
use App\Models\DomainMove;
use App\Models\GatewayEvent;
use App\Models\NodeJob;
use App\Privacy\Period;
use App\Privacy\RetentionRule;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Records kept only to run the service that can still name someone: failed background tasks (an email on its way
 * holds its recipient), notifications from the payment gateways, jobs between server and node, staff's alerts, the
 * progress of what a customer did to many domains at once, and offers of domains that came to nothing (P66). A choice of
 * domains with which nothing was done goes within days.
 */
final class TechnicalRecords implements RetentionRule
{
    public function key(): string
    {
        return 'technical_records';
    }

    public function data(): string
    {
        return __('Technical records that can name you: failed background tasks, notifications from PayPal and BTCPay, messages between our own servers, alerts to our staff, what you did to many domains at once, and offers of domains that nobody accepted');
    }

    public function period(): string
    {
        return __('At most :period', ['period' => Period::days($this->days())]);
    }

    public function reason(): string
    {
        return __('Only needed to fix problems and to recognise a notification that arrives twice.');
    }

    public function apply(CarbonImmutable $now): int
    {
        $before = $now->subDays($this->days());

        return DB::table('failed_jobs')->where('failed_at', '<', $before)->delete()
            + GatewayEvent::query()->where('created_at', '<', $before)->delete()
            + NodeJob::query()
                ->whereIn('status', [NodeJobStatus::Completed->value, NodeJobStatus::Failed->value, NodeJobStatus::Expired->value])
                ->where('updated_at', '<', $before)
                ->delete()
            + DB::table('notifications')->where('created_at', '<', $before)->delete()
            + BulkRun::query()->where('status', BulkRunStatus::Draft->value)
                ->where('created_at', '<', $now->subDays(config()->integer('northname.portfolio.draft_days')))
                ->delete()
            + BulkRun::query()
                ->whereIn('status', [BulkRunStatus::Finished->value, BulkRunStatus::Cancelled->value])
                ->where('finished_at', '<', $before)
                ->delete()
            + DomainMove::query()
                ->whereIn('status', [DomainMoveStatus::Declined->value, DomainMoveStatus::Cancelled->value, DomainMoveStatus::Expired->value])
                ->where('ended_at', '<', $before)
                ->delete();
    }

    private function days(): int
    {
        return config()->integer('northname.retention.technical_record_days');
    }
}
