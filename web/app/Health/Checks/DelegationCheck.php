<?php

namespace App\Health\Checks;

use App\Enums\HealthSeverity;
use App\Enums\RegistryOperationStatus;
use App\Enums\RegistryOperationType;
use App\Health\Dns\DnsAnswer;
use App\Health\Finding;
use App\Health\HealthContext;
use App\Models\RegistryOperation;

/**
 * Does the parent zone (the registry's DNS) hand the domain to the nameservers the registry lists for it (P64)? The
 * parent's own servers are asked directly, so no resolver's cache hides a recent change.
 */
final class DelegationCheck implements HealthCheck
{
    public function run(HealthContext $context): array
    {
        $answer = null;

        foreach (array_slice($context->parents, 0, 3) as $server) {
            $answer = $context->dns->ask($server, $context->name, 'NS');

            if ($answer->reached() || ! $context->hasTime()) {
                break;
            }
        }

        if ($answer === null || ! $answer->reached()) {
            return [Finding::of('delegation.unknown', HealthSeverity::Unknown, ['parent' => $context->parent])];
        }

        $published = HealthContext::hostSet([
            ...$answer->data('NS', $context->name, 'authority'),
            ...$answer->data('NS', $context->name),
        ]);

        if ($answer->status === DnsAnswer::NXDOMAIN || $published === []) {
            $context->delegated = false;

            return [Finding::of('delegation.missing', HealthSeverity::Bad, ['parent' => $context->parent])];
        }

        $context->delegated = true;
        $context->delegation = $published;

        foreach ($answer->additional as $glue) {
            if (in_array($glue->type, ['A', 'AAAA'], true) && in_array($glue->name, $published, true)) {
                $context->glue[$glue->name][] = $glue->data;
            }
        }

        $findings = [];
        $registry = [];

        foreach ($context->domain?->nameservers()->pluck('hostname') ?? [] as $host) {
            if (is_string($host)) {
                $registry[] = $host;
            }
        }

        $registry = HealthContext::hostSet($registry);

        if ($registry !== [] && $registry !== $published) {
            // Just changed through us: the registry's DNS usually follows within hours.
            $changing = RegistryOperation::query()
                ->where('domain_id', $context->domain?->id)
                ->where('type', RegistryOperationType::SetNameservers->value)
                ->where('status', RegistryOperationStatus::Succeeded->value)
                ->where('finished_at', '>=', now()->subDay())
                ->exists();

            $findings[] = Finding::of($changing ? 'delegation.changing' : 'delegation.mismatch', $changing ? HealthSeverity::Info : HealthSeverity::Warn, [
                'published' => $published,
                'registry' => $registry,
            ]);
        }

        if (count($published) === 1) {
            $findings[] = Finding::of('delegation.single', HealthSeverity::Warn, ['host' => $published[0]]);
        }

        return $findings === [] ? [Finding::of('delegation.ok', HealthSeverity::Ok, ['nameservers' => $published])] : $findings;
    }
}
