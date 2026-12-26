<?php

namespace App\Health\Checks;

use App\Enums\HealthSeverity;
use App\Enums\TlsState;
use App\Health\Finding;
use App\Health\HealthContext;

/**
 * Is the certificate of the domain's website, and of www, one a browser accepts (P64)? Only names that point at a
 * public address are looked at; a certificate expiring within `northname.health.certificate_warning_days` is a
 * warning.
 */
final class TlsCheck implements HealthCheck
{
    public function run(HealthContext $context): array
    {
        $web = $context->web;

        if ($web === null) {
            return [];
        }

        $findings = [];

        foreach (['apex' => $context->name, 'www' => 'www.'.$context->name] as $key => $host) {
            $addresses = array_values(array_filter($web[$key], HealthContext::isPublic(...)));
            usort($addresses, fn (string $a, string $b): int => str_contains($a, ':') <=> str_contains($b, ':'));

            if ($addresses === []) {
                continue;
            }

            if (! $context->hasTime()) {
                $findings[] = Finding::of('tls.unknown', HealthSeverity::Unknown, ['host' => $host]);

                continue;
            }

            $result = $context->tls->inspect($host, $addresses[0]);
            $days = $result->expiresAt === null ? null : (int) floor(now()->diffInDays($result->expiresAt, false));
            $params = ['host' => $host];

            if ($result->expiresAt !== null) {
                $params['date'] = $result->expiresAt->toDateString();
            }

            $findings[] = match ($result->state) {
                TlsState::None => Finding::of('tls.none', HealthSeverity::Warn, $params),
                TlsState::Expired => Finding::of('tls.expired', HealthSeverity::Bad, $params),
                TlsState::NameMismatch => Finding::of('tls.name_mismatch', HealthSeverity::Bad, $params + ['names' => array_slice($result->names, 0, 5)]),
                TlsState::Untrusted => Finding::of('tls.untrusted', HealthSeverity::Bad, $params),
                TlsState::Valid => $days !== null && $days <= config()->integer('northname.health.certificate_warning_days')
                    ? Finding::of('tls.expiring', HealthSeverity::Warn, $params + ['days' => $days])
                    : Finding::of('tls.ok', HealthSeverity::Ok, $params),
            };
        }

        return $findings;
    }
}
