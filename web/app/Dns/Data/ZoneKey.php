<?php

namespace App\Dns\Data;

use App\Registry\Data\DnskeyData;
use App\Registry\Data\DsData;

/**
 * A signed zone's key (P41): the DNSKEY the nameservers publish, and the DS record the registry publishes for it
 * (SHA-256), which carries the key for registries that want the key itself. Public, so it is stored on the zone.
 */
final readonly class ZoneKey
{
    public function __construct(public DnskeyData $dnskey, public DsData $ds) {}

    /**
     * @return array{dnskey: array{flags: int, algorithm: int, public_key: string}, ds: array{key_tag: int, algorithm: int, digest_type: int, digest: string}}
     */
    public function toArray(): array
    {
        return ['dnskey' => $this->dnskey->toArray(), 'ds' => $this->ds->toArray()];
    }

    public static function fromArray(mixed $value): ?self
    {
        if (! is_array($value) || ! is_array($value['dnskey'] ?? null) || ! is_array($value['ds'] ?? null)) {
            return null;
        }

        $dnskey = DnskeyData::fromMixed($value['dnskey']);

        if ($dnskey === null) {
            return null;
        }

        return new self($dnskey, DsData::fromMixed($value['ds'], $value['dnskey']));
    }
}
