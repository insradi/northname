<?php

namespace App\Registry\Reconciliation;

use App\Enums\DomainStatus;
use App\Enums\DriftField;
use App\Models\RegistryDrift;

/**
 * A difference's two sides as staff read them in Admin → Registry → Registry drift (P43). Admin-facing: English only.
 */
final class DriftText
{
    public static function ours(RegistryDrift $drift): string
    {
        return match ($drift->field) {
            DriftField::Unknown => 'Not in Northname',
            DriftField::Missing => 'In Northname ('.self::status($drift->getAttribute('ours')).')',
            default => self::value($drift->field, $drift->getAttribute('ours')),
        };
    }

    public static function theirs(RegistryDrift $drift): string
    {
        $text = match ($drift->field) {
            DriftField::Unknown => 'In the registry account',
            DriftField::Missing => 'Not in the registry account',
            DriftField::AutoRenew => 'The registry renews it by itself',
            default => self::value($drift->field, $drift->getAttribute('theirs')),
        };

        return $drift->detail === null || $drift->detail === '' ? $text : "{$text} — {$drift->detail}";
    }

    public static function value(DriftField $field, mixed $value): string
    {
        return match ($field) {
            DriftField::Expiry => is_string($value) && $value !== '' ? $value : 'No expiry date',
            DriftField::Status => self::status($value),
            DriftField::Nameservers => self::nameservers($value),
            DriftField::Ds => self::ds($value),
            DriftField::Lock => $value === true ? 'Locked' : 'Unlocked',
            DriftField::Privacy => $value === true ? 'On: the holder is hidden' : 'Off: the holder is public',
            DriftField::AutoRenew => $value === true ? 'On' : 'Off',
            DriftField::Missing, DriftField::Unknown => '-',
        };
    }

    private static function status(mixed $value): string
    {
        $status = is_string($value) ? DomainStatus::tryFrom($value) : null;

        return $status === null ? 'unknown' : mb_strtolower($status->getLabel());
    }

    private static function nameservers(mixed $value): string
    {
        $hosts = DriftDetector::hostnames($value);

        return $hosts === [] ? 'None' : implode(', ', $hosts);
    }

    private static function ds(mixed $value): string
    {
        $records = [];

        foreach (is_array($value) ? $value : [] as $record) {
            if (is_array($record)) {
                $records[] = sprintf(
                    '%s %s %s %s',
                    (string) ($record['key_tag'] ?? '?'),
                    (string) ($record['algorithm'] ?? '?'),
                    (string) ($record['digest_type'] ?? '?'),
                    substr((string) ($record['digest'] ?? ''), 0, 16).'…',
                );
            }
        }

        return $records === [] ? 'None' : implode('; ', $records);
    }
}
