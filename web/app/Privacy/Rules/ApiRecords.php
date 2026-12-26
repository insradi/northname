<?php

namespace App\Privacy\Rules;

use App\Models\ApiIdempotencyKey;
use App\Models\ApiToken;
use App\Models\WebhookEvent;
use App\Privacy\Period;
use App\Privacy\RetentionRule;
use Carbon\CarbonImmutable;

/**
 * What the customer API leaves behind (P74): what webhooks were told, tokens that have ended, and for a day the answers kept so
 * that a repeated call does nothing twice.
 */
final class ApiRecords implements RetentionRule
{
    public function key(): string
    {
        return 'api_records';
    }

    public function data(): string
    {
        return __('If you use our API: what we have sent to your webhooks, tokens that have ended, and for a day the answers to your programs’ changes');
    }

    public function period(): string
    {
        return __('At most :period', ['period' => Period::days($this->days())]);
    }

    public function reason(): string
    {
        return __('Long enough to find out why something didn’t arrive.');
    }

    public function apply(CarbonImmutable $now): int
    {
        $before = $now->subDays($this->days());

        return ApiIdempotencyKey::query()->where('created_at', '<', $now->subHours(config()->integer('northname.api.idempotency_hours')))->delete()
            // With its deliveries.
            + WebhookEvent::query()->where('created_at', '<', $before)->delete()
            + ApiToken::query()->where('expires_at', '<', $before)->delete();
    }

    private function days(): int
    {
        return config()->integer('northname.retention.webhook_log_days');
    }
}
