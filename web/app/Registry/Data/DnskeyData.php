<?php

namespace App\Registry\Data;

use App\Registry\RegistryError;
use InvalidArgumentException;

/**
 * A DNSKEY record: the public half of a zone's signing key (P41). Registries take DNSSEC either as a DS record, which
 * is a digest of this key, or as the key itself (OVH), so a DS record on its way to a registry can carry the key it
 * was made from. Nothing here is secret.
 */
final readonly class DnskeyData
{
    public string $publicKey;

    public function __construct(public int $flags, public int $algorithm, string $publicKey, public int $protocol = 3)
    {
        $this->publicKey = (string) preg_replace('/\s+/', '', $publicKey);
    }

    /**
     * A key as DNS writes it: "257 3 13 mdsswUyr3DPW…". Null when it isn't one.
     */
    public static function fromPresentation(string $text): ?self
    {
        $parts = preg_split('/\s+/', trim($text)) ?: [];

        if (count($parts) < 4 || ! ctype_digit($parts[0]) || ! ctype_digit($parts[1]) || ! ctype_digit($parts[2])) {
            return null;
        }

        $key = implode('', array_slice($parts, 3));

        if ($key === '' || base64_decode($key, true) === false) {
            return null;
        }

        return new self((int) $parts[0], (int) $parts[2], $key, (int) $parts[1]);
    }

    /**
     * The key stored beside a DS record in an operation's request, if there is one.
     */
    public static function fromMixed(mixed $value): ?self
    {
        if ($value === null) {
            return null;
        }

        $data = is_array($value) ? $value : [];
        $flags = $data['flags'] ?? null;
        $algorithm = $data['algorithm'] ?? null;
        $publicKey = $data['public_key'] ?? null;

        if (! is_int($flags) || ! is_int($algorithm) || ! is_string($publicKey) || $publicKey === '' || base64_decode($publicKey, true) === false) {
            throw RegistryError::permanent(RegistryError::INVALID_REQUEST, 'The DNSKEY in the request is incomplete.');
        }

        return new self($flags, $algorithm, $publicKey);
    }

    /**
     * The key tag, computed as RFC 4034 appendix B does for every algorithm except the retired RSA/MD5.
     */
    public function keyTag(): int
    {
        $sum = 0;
        $bytes = unpack('C*', $this->rdata());

        foreach (array_values($bytes === false ? [] : $bytes) as $index => $byte) {
            $sum += ($index & 1) === 1 ? (int) $byte : (int) $byte << 8;
        }

        $sum += ($sum >> 16) & 0xFFFF;

        return $sum & 0xFFFF;
    }

    /**
     * The DS record for this key at $owner: a digest over the owner name and the key (RFC 4034 section 5.1.4).
     * Digest type 2 is SHA-256 (RFC 4509) and 4 is SHA-384 (RFC 6605).
     */
    public function ds(string $owner, int $digestType = 2): DsData
    {
        $hash = match ($digestType) {
            2 => 'sha256',
            4 => 'sha384',
            default => throw new InvalidArgumentException("Digest type {$digestType} is not supported."),
        };

        return new DsData($this->keyTag(), $this->algorithm, $digestType, hash($hash, self::wireName($owner).$this->rdata()), $this);
    }

    public function presentation(): string
    {
        return "{$this->flags} {$this->protocol} {$this->algorithm} {$this->publicKey}";
    }

    public function equals(self $other): bool
    {
        return $this->flags === $other->flags
            && $this->protocol === $other->protocol
            && $this->algorithm === $other->algorithm
            && $this->publicKey === $other->publicKey;
    }

    /**
     * @return array{flags: int, algorithm: int, public_key: string}
     */
    public function toArray(): array
    {
        return [
            'flags' => $this->flags,
            'algorithm' => $this->algorithm,
            'public_key' => $this->publicKey,
        ];
    }

    /**
     * The key's RDATA in wire format: flags, protocol, algorithm and the key itself.
     */
    private function rdata(): string
    {
        return pack('nCC', $this->flags, $this->protocol, $this->algorithm).(string) base64_decode($this->publicKey, true);
    }

    /**
     * A name in canonical wire format (lower case, length-prefixed labels, the root at the end).
     */
    private static function wireName(string $name): string
    {
        $wire = '';

        foreach (explode('.', strtolower(trim($name, '.'))) as $label) {
            if ($label !== '') {
                $wire .= chr(strlen($label)).$label;
            }
        }

        return $wire."\0";
    }
}
