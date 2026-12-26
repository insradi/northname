<?php

namespace App\NameWatch;

use App\Enums\WatchStage;
use Carbon\CarbonImmutable;

/**
 * What one look at a watched name saw (P65).
 */
final readonly class Sighting
{
    /**
     * @param  CarbonImmutable|null  $freeFrom  When anyone may register it if nobody renews it, where the registry's rules fix the day
     * @param  bool  $sure  Two sources agree, or its time has come. What isn't sure is believed once the next look says the same
     * @param  bool  $vague  Somebody still has it, and that is all that could be learned: not how far it is on its way out
     * @param  bool  $premium  The registry asks a price of its own for it
     */
    public function __construct(
        public WatchStage $stage,
        public ?CarbonImmutable $expiresAt = null,
        public ?CarbonImmutable $freeFrom = null,
        public bool $sure = true,
        public bool $vague = false,
        public bool $premium = false,
    ) {}
}
