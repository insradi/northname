<?php

namespace App\Registry\Pipeline;

use App\Models\Domain;
use App\Models\HolderChange;
use App\Models\RegistryOperation;
use App\Registry\Data\DsData;
use App\Registry\Data\Nameserver;
use App\Registry\RegistryError;
use Carbon\CarbonImmutable;
use Throwable;

/**
 * Typed access to an operation's stored `request`. Anything malformed is a permanent error: retrying won't fix it.
 */
final class OperationRequest
{
    /**
     * @param  array<array-key, mixed>  $data
     */
    private function __construct(private readonly RegistryOperation $operation, private readonly array $data) {}

    public static function of(RegistryOperation $operation): self
    {
        $data = $operation->getAttribute('request');

        return new self($operation, is_array($data) ? $data : []);
    }

    public function domain(): Domain
    {
        $domain = $this->operation->domain;

        if (! $domain instanceof Domain) {
            throw $this->invalid('it has no domain');
        }

        return $domain;
    }

    public function years(): int
    {
        $years = $this->data['years'] ?? 1;

        if (! is_int($years) || $years < 1 || $years > 10) {
            throw $this->invalid('years must be between 1 and 10');
        }

        return $years;
    }

    /**
     * @return list<Nameserver>
     */
    public function nameservers(): array
    {
        $value = $this->data['nameservers'] ?? [];

        if (! is_array($value)) {
            throw $this->invalid('nameservers must be a list');
        }

        $nameservers = [];
        foreach ($value as $nameserver) {
            $nameservers[] = Nameserver::fromMixed($nameserver);
        }

        return $nameservers;
    }

    /**
     * The DS record, with the DNSKEY it was made from when the request has one (Northname DNS zones, P41).
     */
    public function ds(): DsData
    {
        return DsData::fromMixed($this->data['ds'] ?? null, $this->data['dnskey'] ?? null);
    }

    public function locked(): bool
    {
        $locked = $this->data['locked'] ?? null;

        if (! is_bool($locked)) {
            throw $this->invalid('locked must be true or false');
        }

        return $locked;
    }

    /**
     * Whether a hold for abuse is being put on or taken off (P48).
     */
    public function held(): bool
    {
        $held = $this->data['held'] ?? null;

        if (! is_bool($held)) {
            throw $this->invalid('held must be true or false');
        }

        return $held;
    }

    /**
     * Whether the holder is to be kept out of the public record, or shown there (P67).
     */
    public function hidden(): bool
    {
        $hidden = $this->data['hidden'] ?? null;

        if (! is_bool($hidden)) {
            throw $this->invalid('hidden must be true or false');
        }

        return $hidden;
    }

    /**
     * The registry's reference for a transfer away (P49).
     */
    public function reference(): string
    {
        $reference = $this->data['reference'] ?? null;

        if (! is_string($reference) || $reference === '') {
            throw $this->invalid('the transfer-away reference is missing');
        }

        return $reference;
    }

    /**
     * Whether it is one of many domains changed together (P66).
     */
    public function isBulk(): bool
    {
        return is_string($this->data['bulk'] ?? null);
    }

    /**
     * The change of holder the operation is for (P66): the new holder, and the present one's key once they have passed it on.
     */
    public function holderChange(): HolderChange
    {
        $uuid = $this->data['change'] ?? null;

        return (is_string($uuid) ? HolderChange::query()->where('uuid', $uuid)->first() : null)
            ?? throw $this->invalid('the change of holder is missing');
    }

    public function currentExpiry(): CarbonImmutable
    {
        $value = $this->data['current_expiry'] ?? null;

        if (! is_string($value) || $value === '') {
            throw $this->invalid('the current expiry date is missing');
        }

        try {
            return CarbonImmutable::parse($value);
        } catch (Throwable) {
            throw $this->invalid('the current expiry date is not a date');
        }
    }

    /**
     * @return list<string>
     */
    public function domains(): array
    {
        $value = $this->data['domains'] ?? null;
        $domains = [];

        foreach (is_array($value) ? $value : [] as $domain) {
            if (is_string($domain) && $domain !== '') {
                $domains[] = $domain;
            }
        }

        if ($domains === []) {
            throw $this->invalid('no domains to check');
        }

        return $domains;
    }

    private function invalid(string $problem): RegistryError
    {
        return RegistryError::permanent(
            RegistryError::INVALID_REQUEST,
            "The {$this->operation->type->value} request is invalid: {$problem}.",
        );
    }
}
