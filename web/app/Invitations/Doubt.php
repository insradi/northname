<?php

namespace App\Invitations;

/**
 * Why an invitation may not count (P71): kept with it, for staff.
 */
final readonly class Doubt
{
    /**
     * @param  bool  $sure  It doesn't count; otherwise a person looks at it
     */
    public function __construct(
        public string $reason,
        public string $detail,
        public bool $sure,
    ) {}
}
