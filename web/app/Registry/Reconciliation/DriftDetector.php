<?php

namespace App\Registry\Reconciliation;

use App\Enums\DomainStatus;
use App\Enums\DriftField;
use App\Models\Domain;
use App\Models\DomainDsRecord;
use App\Models\DomainNameserver;
use App\Registry\Data\DomainInfo;
use App\Registry\Data\DomainSnapshot;
use App\Registry\Data\DsData;
use App\Registry\Data\Nameserver;
use Carbon\CarbonInterface;

/**
 * Compares one domain's record with what its registry reports (P43), only on the fields the registry reported. The
 * values are kept in fixed shapes, so the same difference seen twice compares equal and accepting it can apply it:
 *
 * - expiry: a Y-m-d date (or null);
 * - status: a DomainStatus value;
 * - nameservers: a list of {hostname, addresses}, sorted by hostname;
 * - ds: a list of {key_tag, algorithm, digest_type, digest}, sorted;
 * - lock, privacy and auto_renew: booleans.
 *
 * Whether the holder is hidden (P67) is compared only once we know how it was here: a domain from before that has nothing
 * to differ from, and RegistryReconciliation learns it from the registry.
 *
 * A status only differs where it means something: the calendar (P42) moves an active domain to expired within the
 * hour, so "active here, expired at the registry" with the same expiry date is not a difference.
 */
class DriftDetector
{
    /**
     * @return list<Difference>
     */
    public function compare(Domain $domain, DomainSnapshot $snapshot, CarbonInterface $now): array
    {
        $info = $snapshot->info;
        $differences = [];

        if ($snapshot->reports(DriftField::Expiry) && $info->expiresAt !== null) {
            $ours = $this->ours($domain, DriftField::Expiry);
            $theirs = $info->expiresAt->toDateString();

            if ($ours !== $theirs) {
                $differences[] = new Difference(DriftField::Expiry, $ours, $theirs);
            }
        }

        if ($snapshot->reports(DriftField::Status)) {
            $theirs = $this->registryStatus($info, $now);

            if ($this->statusDiffers($domain->status, $theirs)) {
                $differences[] = new Difference(DriftField::Status, $domain->status->value, $theirs->value);
            }
        }

        if ($snapshot->reports(DriftField::Nameservers)) {
            $ours = $this->ours($domain, DriftField::Nameservers);
            $theirs = self::nameservers($info->nameservers);

            if (self::hostnames($ours) !== self::hostnames($theirs)) {
                $differences[] = new Difference(DriftField::Nameservers, $ours, $theirs);
            }
        }

        if ($snapshot->reports(DriftField::Ds)) {
            $ours = $this->ours($domain, DriftField::Ds);
            $theirs = self::ds($info->dsRecords);

            if ($ours !== $theirs) {
                $differences[] = new Difference(DriftField::Ds, $ours, $theirs);
            }
        }

        if ($snapshot->reports(DriftField::Lock) && $info->transferLocked !== null && (bool) $domain->getAttribute('transfer_lock') !== $info->transferLocked) {
            $differences[] = new Difference(DriftField::Lock, (bool) $domain->getAttribute('transfer_lock'), $info->transferLocked);
        }

        if ($snapshot->reports(DriftField::Privacy) && $domain->whois_privacy !== null && $domain->whois_privacy !== $info->hidden) {
            $differences[] = new Difference(DriftField::Privacy, $domain->whois_privacy, $info->hidden);
        }

        if ($snapshot->reports(DriftField::AutoRenew) && $snapshot->autoRenew === true) {
            $differences[] = new Difference(DriftField::AutoRenew, false, true);
        }

        return $differences;
    }

    /**
     * Where the registry's own words put the domain: redemption and pending delete where it says so, otherwise by its
     * expiry date. Words it uses for anything else are left alone.
     */
    public function registryStatus(DomainInfo $info, CarbonInterface $now): DomainStatus
    {
        foreach ($info->statuses as $status) {
            $word = mb_strtolower(str_replace([' ', '_', '-'], '', $status));

            // OVH calls redemption "restorable".
            if (str_contains($word, 'redemption') || in_array($word, ['pendingrestore', 'restorable'], true)) {
                return DomainStatus::Redemption;
            }

            if ($word === 'pendingdelete' || $word === 'deleted') {
                return DomainStatus::Deleted;
            }
        }

        return $info->expiresAt !== null && $info->expiresAt->lessThanOrEqualTo($now) ? DomainStatus::Expired : DomainStatus::Active;
    }

    /**
     * Northname's side of a field, in the stored shape.
     */
    public function ours(Domain $domain, DriftField $field): mixed
    {
        $expires = $domain->getAttribute('expires_at');

        return match ($field) {
            DriftField::Expiry => $expires instanceof CarbonInterface ? $expires->toDateString() : null,
            DriftField::Status => $domain->status->value,
            DriftField::Nameservers => self::nameservers($domain->nameservers()->get()->map(
                fn (DomainNameserver $row): Nameserver => new Nameserver((string) $row->getAttribute('hostname'), self::glue($row)),
            )->all()),
            DriftField::Ds => self::ds($domain->dsRecords()->get()->map(
                fn (DomainDsRecord $row): DsData => new DsData($row->key_tag, $row->algorithm, $row->digest_type, $row->digest),
            )->all()),
            DriftField::Lock => (bool) $domain->getAttribute('transfer_lock'),
            DriftField::Privacy => $domain->whois_privacy,
            DriftField::AutoRenew => false,
            DriftField::Missing, DriftField::Unknown => null,
        };
    }

    /**
     * @param  array<array-key, Nameserver>  $nameservers
     * @return list<array{hostname: string, addresses: list<string>}>
     */
    public static function nameservers(array $nameservers): array
    {
        $rows = [];

        foreach ($nameservers as $nameserver) {
            $addresses = $nameserver->addresses;
            sort($addresses);
            $rows[$nameserver->hostname] = ['hostname' => $nameserver->hostname, 'addresses' => $addresses];
        }

        ksort($rows);

        return array_values($rows);
    }

    /**
     * @param  array<array-key, DsData>  $records
     * @return list<array{key_tag: int, algorithm: int, digest_type: int, digest: string}>
     */
    public static function ds(array $records): array
    {
        $rows = [];

        foreach ($records as $record) {
            $row = $record->toArray();
            $rows[implode(' ', $row)] = $row;
        }

        ksort($rows);

        return array_values($rows);
    }

    /**
     * The hostnames alone: registries report glue addresses unevenly, so only the names decide a difference.
     *
     * @param  mixed  $nameservers  A stored nameserver list
     * @return list<string>
     */
    public static function hostnames(mixed $nameservers): array
    {
        $hosts = [];

        foreach (is_array($nameservers) ? $nameservers : [] as $nameserver) {
            $host = is_array($nameserver) ? ($nameserver['hostname'] ?? null) : null;

            if (is_string($host) && $host !== '') {
                $hosts[] = $host;
            }
        }

        sort($hosts);

        return $hosts;
    }

    /**
     * @return list<string>
     */
    private static function glue(DomainNameserver $row): array
    {
        $addresses = [];

        foreach (['ipv4', 'ipv6'] as $column) {
            $address = $row->getAttribute($column);

            if (is_string($address) && $address !== '') {
                $addresses[] = $address;
            }
        }

        return $addresses;
    }

    private function statusDiffers(DomainStatus $ours, DomainStatus $theirs): bool
    {
        return match (true) {
            // Renewed at the registry, lapsed here.
            in_array($ours, [DomainStatus::Expired, DomainStatus::Redemption, DomainStatus::Deleted], true) && $theirs === DomainStatus::Active => true,
            // In redemption or being deleted there, fine here.
            in_array($ours, [DomainStatus::Active, DomainStatus::Expired], true) && in_array($theirs, [DomainStatus::Redemption, DomainStatus::Deleted], true) => true,
            $ours === DomainStatus::Redemption && $theirs === DomainStatus::Deleted => true,
            default => false,
        };
    }
}
