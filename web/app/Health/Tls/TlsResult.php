<?php

namespace App\Health\Tls;

use App\Enums\TlsState;
use Carbon\CarbonImmutable;

/**
 * What a website's certificate looked like (P64): its state as a browser would judge it, when it expires, the names it
 * covers and who issued it (when a certificate was seen at all).
 */
final readonly class TlsResult
{
    /**
     * @param  list<string>  $names
     */
    public function __construct(
        public TlsState $state,
        public ?CarbonImmutable $expiresAt = null,
        public array $names = [],
        public ?string $issuer = null,
    ) {}
}
