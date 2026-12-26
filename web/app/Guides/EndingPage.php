<?php

namespace App\Guides;

use App\Models\Tld;

/**
 * What the page of one ending shows (P70, App\Guides\EndingPages): its prices of this moment and what the catalogue knows.
 */
final readonly class EndingPage
{
    /**
     * @param  string  $name  With its dot, as people read it: ".fi", ".рус"
     * @param  array{register: ?int, renew: ?int, transfer: ?int, restore: ?int}  $prices  Cents, for one year
     * @param  array<int, int>  $periods  Years => what registering for so long costs altogether, in cents
     * @param  array<string, string>  $facts  Heading => what there is to say
     * @param  list<string>  $afterExpiry  What happens to a name that isn't renewed, in sentences
     * @param  Guide|null  $guide  What somebody has written about the ending
     */
    public function __construct(
        public Tld $tld,
        public string $name,
        public string $summary,
        public array $prices,
        public array $periods,
        public array $facts,
        public array $afterExpiry,
        public ?Guide $guide,
    ) {}

    /**
     * Whether new names can be ordered now.
     */
    public function isSold(): bool
    {
        return $this->prices['register'] !== null && $this->prices['renew'] !== null;
    }
}
