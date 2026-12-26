<?php

namespace App\Health\Checks;

use App\Enums\HealthSeverity;
use App\Health\Finding;
use App\Health\HealthContext;
use Carbon\CarbonInterface;

/**
 * How long until the registration runs out (P64), from the expiry date the registry last gave: a warning within
 * `northname.health.expiry_warning_days`, a problem within `expiry_problem_days`, and once it has passed.
 */
final class ExpiryCheck implements HealthCheck
{
    public function run(HealthContext $context): array
    {
        $expires = $context->domain?->getAttribute('expires_at');

        if (! $expires instanceof CarbonInterface) {
            return [];
        }

        $days = (int) floor(now()->diffInDays($expires, false));
        $params = ['date' => $expires->toDateString(), 'days' => max(0, $days)];

        return [match (true) {
            $expires->isPast() => Finding::of('expiry.expired', HealthSeverity::Bad, $params),
            $days <= config()->integer('northname.health.expiry_problem_days') => Finding::of('expiry.soon', HealthSeverity::Bad, $params),
            $days <= config()->integer('northname.health.expiry_warning_days') => Finding::of('expiry.soon', HealthSeverity::Warn, $params),
            default => Finding::of('expiry.ok', HealthSeverity::Ok, $params),
        }];
    }
}
