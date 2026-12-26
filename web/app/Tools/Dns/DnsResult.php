<?php

namespace App\Tools\Dns;

use App\Health\Dns\DnsRecordLine;

/**
 * What the DNS lookup found (P70).
 */
final readonly class DnsResult
{
    public const FOUND = 'found';

    /** The name is there, but has no such records. */
    public const NOTHING = 'nothing';

    /** There is no such name. */
    public const NO_NAME = 'no_name';

    /** Nobody answered, so nobody can tell. */
    public const UNKNOWN = 'unknown';

    /**
     * @param  string|null  $type  The type asked for, or null for the usual ones together
     * @param  list<DnsRecordLine>  $records
     * @param  list<NameserverView>  $servers
     * @param  bool  $direct  Read from the domain's own nameservers, rather than from a resolver's memory
     */
    public function __construct(
        public string $state,
        public string $name,
        public ?string $type,
        public ?string $zone = null,
        public array $records = [],
        public array $servers = [],
        public bool $direct = false,
    ) {}

    /**
     * Whether every nameserver that answered gave the same answer.
     */
    public function agree(): bool
    {
        return ! array_any($this->servers, fn (NameserverView $server): bool => $server->state === NameserverView::OTHER);
    }
}
