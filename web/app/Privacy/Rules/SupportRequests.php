<?php

namespace App\Privacy\Rules;

use App\Enums\SupportTicketStatus;
use App\Models\SupportTicket;
use App\Privacy\Period;
use App\Privacy\RetentionRule;
use Carbon\CarbonImmutable;

/**
 * Closed support requests (P58) with every message in them: what was asked and answered, for the claims period, even
 * after the customer closed their account. The address a web request came from is shortened sooner (IpAddresses).
 */
final class SupportRequests implements RetentionRule
{
    public function key(): string
    {
        return 'support_requests';
    }

    public function data(): string
    {
        return __('Support requests and our conversations about them, with your name and email address');
    }

    public function period(): string
    {
        return __(':period after the request is closed, even if you close your account', ['period' => Period::years($this->years())]);
    }

    public function reason(): string
    {
        return __('To show what you asked and what we answered, should there be a disagreement later.');
    }

    public function apply(CarbonImmutable $now): int
    {
        // Their messages go with them (a foreign key that cascades).
        return SupportTicket::query()
            ->where('status', SupportTicketStatus::Closed->value)
            ->where('closed_at', '<', $now->subYears($this->years()))
            ->delete();
    }

    private function years(): int
    {
        return config()->integer('northname.retention.support_request_years');
    }
}
