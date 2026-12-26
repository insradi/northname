<?php

namespace App\Privacy\Rules;

use App\Dns\DnsHistory;
use App\Models\Domain;
use App\Models\WebForward;
use App\Privacy\Period;
use App\Privacy\RetentionRule;
use Carbon\CarbonImmutable;

/**
 * The history of changes to a zone on Northname DNS (P64), which also records who made each change, and where a domain
 * sent its visitors (P61) once it has left.
 */
final class ZoneHistory implements RetentionRule
{
    public function __construct(private readonly DnsHistory $history) {}

    public function key(): string
    {
        return 'zone_history';
    }

    public function data(): string
    {
        return __('The history of changes to a zone on :brand DNS, who made them, and where a domain that has left sent its visitors');
    }

    public function period(): string
    {
        return Period::months(config()->integer('northname.dns.history_months'));
    }

    public function reason(): string
    {
        return __('So a change can be looked up and undone.');
    }

    public function apply(CarbonImmutable $now): int
    {
        $left = Domain::query()->where('left_at', '<', $now->subMonths(config()->integer('northname.dns.history_months')))->select('id');

        return $this->history->prune($now) + WebForward::query()->whereIn('domain_id', $left)->delete();
    }
}
