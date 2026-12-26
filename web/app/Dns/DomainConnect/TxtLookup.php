<?php

namespace App\Dns\DomainConnect;

/**
 * Reads TXT records from public DNS (P63): the public keys services sign Domain Connect links with. Tests bind
 * FakeTxtLookup instead.
 */
interface TxtLookup
{
    /**
     * The text of each TXT record at $name (a record's strings joined); none when there are none or DNS can't be
     * asked.
     *
     * @return list<string>
     */
    public function txt(string $name): array;
}
