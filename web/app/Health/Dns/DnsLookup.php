<?php

namespace App\Health\Dns;

use App\Enums\DnssecValidation;

/**
 * DNS as the health check sees it (P64): one nameserver asked directly, the resolver, and DNSSEC validation from the
 * root. DigLookup asks the real DNS with dig and delv; tests bind FakeDnsLookup.
 */
interface DnsLookup
{
    /**
     * Asks one nameserver (an address or a host name) directly, without recursion.
     */
    public function ask(string $server, string $name, string $type): DnsAnswer;

    /**
     * Asks the resolver, with DNSSEC checking off: what the records are, whether or not they validate.
     */
    public function resolve(string $name, string $type): DnsAnswer;

    /**
     * Whether the answer for $name validates from the DNS root.
     */
    public function validation(string $name, string $type): DnssecValidation;
}
