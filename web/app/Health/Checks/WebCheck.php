<?php

namespace App\Health\Checks;

use App\Enums\HealthSeverity;
use App\Forwarding\ForwardTarget;
use App\Forwarding\WebHost;
use App\Forwarding\WebHosts;
use App\Health\Finding;
use App\Health\HealthContext;

/**
 * Do the domain and www point somewhere (P64)? A domain with neither simply has no website, which is fine; one
 * without the other loses the visitors who type the missing name. One that leads to the service box is forwarded or
 * shows our page (P61).
 */
final class WebCheck implements HealthCheck
{
    public function run(HealthContext $context): array
    {
        if ($context->delegated !== true) {
            return [];
        }

        if (! $context->hasTime()) {
            return [Finding::of('web.unknown', HealthSeverity::Unknown)];
        }

        $apex = $context->addresses($context->name);
        $www = $context->addresses('www.'.$context->name);

        if ($apex === null || $www === null) {
            return [Finding::of('web.unknown', HealthSeverity::Unknown)];
        }

        $context->web = ['apex' => $apex, 'www' => $www];
        $here = $apex !== [] && $www !== [] ? $this->atTheBox($context, $apex) : null;

        return [match (true) {
            $here?->forward !== null => Finding::of('web.forwarded', HealthSeverity::Ok, ['target' => ForwardTarget::readable($here->forward->target)]),
            $here !== null => Finding::of('web.parked', HealthSeverity::Info),
            $apex === [] && $www === [] => Finding::of('web.none', HealthSeverity::Info),
            $apex === [] => Finding::of('web.apex_missing', HealthSeverity::Warn),
            $www === [] => Finding::of('web.www_missing', HealthSeverity::Warn),
            default => Finding::of('web.ok', HealthSeverity::Ok),
        }];
    }

    /**
     * What the service box shows for the domain itself, when that is where it leads.
     *
     * @param  list<string>  $addresses
     */
    private function atTheBox(HealthContext $context, array $addresses): ?WebHost
    {
        $packed = fn (mixed $address): string|false => is_string($address) ? @inet_pton($address) : false;
        $box = array_map($packed, config()->array('northname.service_box.addresses'));

        return $context->domain === null || array_any($addresses, fn (string $address): bool => ! in_array($packed($address), $box, true))
            ? null
            : app(WebHosts::class)->of($context->domain)[$context->name] ?? null;
    }
}
