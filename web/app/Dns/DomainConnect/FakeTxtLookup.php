<?php

namespace App\Dns\DomainConnect;

/**
 * TXT records from memory, for tests: `set()` what a name should answer.
 */
class FakeTxtLookup implements TxtLookup
{
    /** @var array<string, list<string>> */
    private array $records = [];

    /** @var list<string> */
    public array $asked = [];

    /**
     * @param  list<string>  $texts
     */
    public function set(string $name, array $texts): self
    {
        $this->records[strtolower(rtrim($name, '.'))] = $texts;

        return $this;
    }

    public function txt(string $name): array
    {
        $this->asked[] = $name;

        return $this->records[strtolower(rtrim($name, '.'))] ?? [];
    }
}
