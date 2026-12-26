<?php

namespace App\Registry\Data;

final readonly class RegisterRequest
{
    /**
     * @param  string  $domain  ASCII (punycode) name, lowercase
     * @param  list<Nameserver>  $nameservers  Empty = the backend's default nameservers
     */
    public function __construct(
        public string $domain,
        public int $years,
        public ContactSet $contacts,
        public array $nameservers = [],
    ) {}
}
