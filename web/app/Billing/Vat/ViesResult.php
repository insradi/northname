<?php

namespace App\Billing\Vat;

/**
 * What VIES said about one VAT ID, kept as evidence on the invoice (P35).
 */
final readonly class ViesResult
{
    public function __construct(
        public string $vatId,
        public bool $valid,
        public bool $reachable,
        public ?string $name = null,
        public ?string $address = null,
        public ?string $checkedAt = null,
        public ?string $requestIdentifier = null,
        public ?string $problem = null,
    ) {}

    public static function unreachable(string $vatId, string $problem): self
    {
        return new self($vatId, valid: false, reachable: false, checkedAt: now()->toIso8601String(), problem: $problem);
    }

    /**
     * The ID must belong to the country the customer says they are in.
     */
    public function countryMatches(string $countryCode): bool
    {
        return strtoupper(substr($this->vatId, 0, 2)) === strtoupper($countryCode);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'vat_id' => $this->vatId,
            'valid' => $this->valid,
            'reachable' => $this->reachable,
            'name' => $this->name,
            'address' => $this->address,
            'checked_at' => $this->checkedAt,
            'request_identifier' => $this->requestIdentifier,
            'problem' => $this->problem,
        ];
    }

    /**
     * What goes on the invoice: proof of the check, without repeating the customer's address.
     *
     * @return array<string, mixed>
     */
    public function evidence(): array
    {
        return array_filter([
            'valid' => $this->valid,
            'reachable' => $this->reachable,
            'checked_at' => $this->checkedAt,
            'request_identifier' => $this->requestIdentifier,
            'problem' => $this->problem,
        ], fn (mixed $value): bool => $value !== null);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public static function fromArray(array $data): self
    {
        return new self(
            vatId: (string) ($data['vat_id'] ?? ''),
            valid: (bool) ($data['valid'] ?? false),
            reachable: (bool) ($data['reachable'] ?? false),
            name: is_string($data['name'] ?? null) ? $data['name'] : null,
            address: is_string($data['address'] ?? null) ? $data['address'] : null,
            checkedAt: is_string($data['checked_at'] ?? null) ? $data['checked_at'] : null,
            requestIdentifier: is_string($data['request_identifier'] ?? null) ? $data['request_identifier'] : null,
            problem: is_string($data['problem'] ?? null) ? $data['problem'] : null,
        );
    }
}
