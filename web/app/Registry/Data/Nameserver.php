<?php

namespace App\Registry\Data;

use App\Registry\RegistryError;

final readonly class Nameserver
{
    public string $hostname;

    /**
     * @param  list<string>  $addresses  Glue IPv4/IPv6 addresses, only for nameservers inside the domain itself
     */
    public function __construct(string $hostname, public array $addresses = [])
    {
        $this->hostname = strtolower(rtrim(trim($hostname), '.'));
    }

    /**
     * Accepts a hostname string or ['hostname' => ..., 'addresses' => [...]] from an operation request.
     */
    public static function fromMixed(mixed $value): self
    {
        if (is_string($value) && $value !== '') {
            return new self($value);
        }

        $hostname = is_array($value) ? ($value['hostname'] ?? null) : null;

        if (! is_string($hostname) || $hostname === '') {
            throw RegistryError::permanent(RegistryError::INVALID_REQUEST, 'A nameserver in the request has no hostname.');
        }

        $addresses = [];
        foreach ((array) ($value['addresses'] ?? []) as $address) {
            if (is_string($address) && filter_var($address, FILTER_VALIDATE_IP) !== false) {
                $addresses[] = $address;
            }
        }

        return new self($hostname, $addresses);
    }

    /**
     * @return array{hostname: string, addresses: list<string>}
     */
    public function toArray(): array
    {
        return ['hostname' => $this->hostname, 'addresses' => $this->addresses];
    }
}
