<?php

namespace App\Registry\Data;

/**
 * What a registry says about the domains it was asked about (P43). Only `missing` means "not in our account": a name
 * the registry couldn't answer for is `unreadable`, and never counts as gone.
 */
final readonly class RegistrySnapshot
{
    /**
     * @param  array<string, DomainSnapshot>  $found  In our account, by name
     * @param  list<string>  $missing  Asked about, and not in our account
     * @param  array<string, string>  $unreadable  Asked about, and the registry couldn't say: name => why
     * @param  list<string>  $unreached  Not asked yet because the time ran out; a later job asks
     * @param  list<string>|null  $account  Every name in the account, when the registry can list it
     * @param  array<string, string>  $notes  What the registry said about a missing name, where it helps staff
     */
    public function __construct(
        public array $found = [],
        public array $missing = [],
        public array $unreadable = [],
        public array $unreached = [],
        public ?array $account = null,
        public array $notes = [],
    ) {}
}
