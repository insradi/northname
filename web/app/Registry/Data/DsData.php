<?php

namespace App\Registry\Data;

use App\Registry\RegistryError;

/**
 * A DS record. Since P41 it can carry the DNSKEY it was made from, for registries that publish the key itself (OVH);
 * the key takes no part in comparing records, and `toArray()` stays the DS alone (the `domain_ds_records` columns).
 */
final readonly class DsData
{
    public string $digest;

    public function __construct(public int $keyTag, public int $algorithm, public int $digestType, string $digest, public ?DnskeyData $key = null)
    {
        $this->digest = strtolower($digest);
    }

    public static function fromMixed(mixed $value, mixed $key = null): self
    {
        $data = is_array($value) ? $value : [];
        $keyTag = $data['key_tag'] ?? null;
        $algorithm = $data['algorithm'] ?? null;
        $digestType = $data['digest_type'] ?? null;
        $digest = $data['digest'] ?? null;

        if (! is_int($keyTag) || ! is_int($algorithm) || ! is_int($digestType) || ! is_string($digest) || ! ctype_xdigit($digest)) {
            throw RegistryError::permanent(RegistryError::INVALID_REQUEST, 'The DS record in the request is incomplete.');
        }

        return new self($keyTag, $algorithm, $digestType, $digest, DnskeyData::fromMixed($key));
    }

    public function equals(self $other): bool
    {
        return $this->keyTag === $other->keyTag
            && $this->algorithm === $other->algorithm
            && $this->digestType === $other->digestType
            && $this->digest === $other->digest;
    }

    /**
     * @return array{key_tag: int, algorithm: int, digest_type: int, digest: string}
     */
    public function toArray(): array
    {
        return [
            'key_tag' => $this->keyTag,
            'algorithm' => $this->algorithm,
            'digest_type' => $this->digestType,
            'digest' => $this->digest,
        ];
    }

    /**
     * What an add_ds or remove_ds operation stores: the DS record, and the key it was made from when it is known.
     *
     * @return array<string, array<string, int|string>>
     */
    public function toRequest(): array
    {
        return $this->key === null
            ? ['ds' => $this->toArray()]
            : ['ds' => $this->toArray(), 'dnskey' => $this->key->toArray()];
    }
}
