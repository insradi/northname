<?php

namespace App\Tools\Dns;

/**
 * How one of a domain's nameservers answered the question (P70), beside the others.
 */
final readonly class NameserverView
{
    public const SAME = 'same';

    /** It gave another answer than the one shown. */
    public const OTHER = 'other';

    public const SILENT = 'silent';

    /** It answered, but doesn't have the domain. */
    public const REFUSED = 'refused';

    /** Its name leads to no address on the internet. */
    public const NOWHERE = 'nowhere';

    /** We ran out of time before its turn. */
    public const NOT_ASKED = 'not_asked';

    public function __construct(
        public string $host,
        public ?string $address,
        public string $state,
    ) {}
}
