<?php

namespace App\Registry\Data;

final readonly class Availability
{
    /**
     * @param  bool  $unknown  The registry was asked and wouldn't say. The name is neither free nor taken then, and asking
     *                         again at once won't help, unlike for a name an adapter leaves out of its answer
     */
    public function __construct(
        public string $domain,
        public bool $available,
        public bool $premium = false,
        public ?string $reason = null,
        public bool $unknown = false,
    ) {}

    public static function unknown(string $domain, string $reason): self
    {
        return new self($domain, false, reason: $reason, unknown: true);
    }

    /**
     * @return array{domain: string, available: bool, premium: bool, reason: ?string}
     */
    public function toSummary(): array
    {
        return [
            'domain' => $this->domain,
            'available' => $this->available,
            'premium' => $this->premium,
            'reason' => $this->reason,
        ];
    }
}
