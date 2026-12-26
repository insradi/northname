<?php

namespace App\Storefront;

final readonly class SearchResult
{
    public const AVAILABLE = 'available';

    public const TAKEN = 'taken';

    public const PREMIUM = 'premium';

    /** The registry couldn't be asked right now. */
    public const UNKNOWN = 'unknown';

    /**
     * Not answered yet (P29). With hundreds of endings and a registry that answers one name a second, a result
     * appears straight away and fills in when its answer arrives; this is the state in between.
     */
    public const CHECKING = 'checking';

    public function __construct(
        public string $domain,
        public string $label,
        public string $tld,
        public bool $direct,
        public string $status,
        public ?int $priceCents,
        /** What a year costs after the first one, at today's prices (P72). */
        public ?int $renewalCents = null,
    ) {}

    public function canBeOrdered(): bool
    {
        // No renewal price means the ending isn't fully priced, and nothing half-priced is ever sold (P15, P72).
        return $this->status === self::AVAILABLE && $this->priceCents !== null && $this->renewalCents !== null;
    }

    /**
     * @return array{domain: string, label: string, tld: string, direct: bool, status: string, price_cents: int|null, renewal_cents: int|null}
     */
    public function toArray(): array
    {
        return [
            'domain' => $this->domain,
            'label' => $this->label,
            'tld' => $this->tld,
            'direct' => $this->direct,
            'status' => $this->status,
            'price_cents' => $this->priceCents,
            'renewal_cents' => $this->renewalCents,
        ];
    }
}
