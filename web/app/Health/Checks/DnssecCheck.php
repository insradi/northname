<?php

namespace App\Health\Checks;

use App\Enums\DnssecValidation;
use App\Enums\HealthSeverity;
use App\Health\Finding;
use App\Health\HealthContext;
use App\Registry\Data\DnskeyData;
use App\Registry\Data\DsData;
use InvalidArgumentException;

/**
 * Is DNSSEC either valid from the root or cleanly off (P64)? The DS records come from the parent's own servers and
 * the keys from the domain's nameservers, so a DS record that matches no key is named as such; validation itself
 * is delv's, from the root's key.
 */
final class DnssecCheck implements HealthCheck
{
    public function run(HealthContext $context): array
    {
        if ($context->delegated !== true) {
            return [];
        }

        $ds = null;

        foreach (array_slice($context->parents, 0, 3) as $server) {
            $answer = $context->dns->ask($server, $context->name, 'DS');

            if ($answer->reached()) {
                $ds = array_values(array_filter(array_map(self::ds(...), $answer->data('DS', $context->name))));

                break;
            }
        }

        $context->ds = $ds;

        if ($ds === null || ! $context->hasTime()) {
            return [Finding::of('dnssec.unknown', HealthSeverity::Unknown)];
        }

        $keys = null;

        if ($context->answering !== []) {
            $answer = $context->dns->ask($context->answering[0], $context->name, 'DNSKEY');
            $keys = $answer->reached() ? array_values(array_filter(array_map(DnskeyData::fromPresentation(...), $answer->data('DNSKEY', $context->name)))) : null;
        }

        $context->keys = $keys;

        if ($ds === []) {
            return [Finding::of($keys === null || $keys === [] ? 'dnssec.off' : 'dnssec.not_published', HealthSeverity::Info)];
        }

        if ($keys !== null && ! self::anyMatches($ds, $keys, $context->name)) {
            return [Finding::of('dnssec.ds_mismatch', HealthSeverity::Bad, [
                'tags' => array_map(fn (DsData $record): string => (string) $record->keyTag, $ds),
            ])];
        }

        return [match ($context->dns->validation($context->name, 'SOA')) {
            DnssecValidation::Secure => Finding::of('dnssec.ok', HealthSeverity::Ok),
            DnssecValidation::Bogus => Finding::of('dnssec.bogus', HealthSeverity::Bad),
            // A DS record with an algorithm resolvers don't know: they treat the domain as unsigned.
            DnssecValidation::Insecure => Finding::of('dnssec.off', HealthSeverity::Info),
            DnssecValidation::Unknown => Finding::of('dnssec.unknown', HealthSeverity::Unknown),
        }];
    }

    /**
     * A DS record as dig presents it ("10768 13 2 CAEDB841… C0074BD2"); null when it can't be read.
     */
    private static function ds(string $data): ?DsData
    {
        $parts = preg_split('/\s+/', trim($data)) ?: [];

        if (count($parts) < 4 || ! ctype_digit($parts[0]) || ! ctype_digit($parts[1]) || ! ctype_digit($parts[2])) {
            return null;
        }

        return new DsData((int) $parts[0], (int) $parts[1], (int) $parts[2], implode('', array_slice($parts, 3)));
    }

    /**
     * @param  list<DsData>  $ds
     * @param  list<DnskeyData>  $keys
     */
    private static function anyMatches(array $ds, array $keys, string $name): bool
    {
        // A digest type we can't compute (SHA-1) is left to validation.
        return array_any($ds, fn (DsData $record): bool => self::matches($record, $keys, $name) !== false);
    }

    /**
     * Whether a DS record is that of one of the keys; null when its digest can't be computed here.
     *
     * @param  list<DnskeyData>  $keys
     */
    public static function matches(DsData $record, array $keys, string $name): ?bool
    {
        foreach ($keys as $key) {
            try {
                if ($key->ds($name, $record->digestType)->equals($record)) {
                    return true;
                }
            } catch (InvalidArgumentException) {
                return null;
            }
        }

        return false;
    }
}
