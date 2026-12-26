<?php

namespace App\Forwarding;

use App\Models\WebForward;

/**
 * One name the service box answers for on behalf of a customer (P61), and what its visitors get.
 */
final readonly class WebHost
{
    public const FORWARD = 'forward';

    public const PARKED = 'parked';

    /** The parked page, saying that the domain is for sale. */
    public const SALE = 'sale';

    public const SUSPENDED = 'suspended';

    /** What is a page of ours, not another address. */
    public const PAGES = [self::PARKED, self::SALE, self::SUSPENDED];

    /**
     * @param  string  $domain  The domain the name belongs to, in its own letters
     */
    public function __construct(
        public string $host,
        public string $shows,
        public string $domain,
        public ?WebForward $forward = null,
    ) {}
}
