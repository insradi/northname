<?php

namespace App\Privacy\Rules;

use App\Models\NameWatch;
use App\Privacy\Period;
use App\Privacy\RetentionRule;
use Carbon\CarbonImmutable;

/**
 * Names a customer had us watch (P65), once the watch has ended. One the customer stops is deleted at once.
 */
final class EndedWatches implements RetentionRule
{
    public function key(): string
    {
        return 'ended_watches';
    }

    public function data(): string
    {
        return __('Names you asked us to watch, after the watch has ended');
    }

    public function period(): string
    {
        return Period::days(config()->integer('northname.retention.ended_watch_days'));
    }

    public function reason(): string
    {
        return __('So you can see how it ended and start it again. One you stop yourself is deleted at once.');
    }

    public function apply(CarbonImmutable $now): int
    {
        return NameWatch::query()->where('ended_at', '<', $now->subDays(config()->integer('northname.retention.ended_watch_days')))->delete();
    }
}
