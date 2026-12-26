<?php

namespace App\Dns\Data;

use App\Enums\DnsRecordType;

/**
 * The records of one name and type in a zone, as a provider publishes them: one TTL for all of them.
 */
final readonly class RecordSet
{
    /**
     * @param  string  $name  Relative to the zone, "@" for the zone itself
     * @param  list<string>  $contents  As the nameservers publish them
     */
    public function __construct(
        public string $name,
        public DnsRecordType $type,
        public int $ttl,
        public array $contents,
    ) {}

    public function key(): string
    {
        return $this->name.' '.$this->type->value;
    }

    /**
     * The same set whatever order its records were written in.
     */
    public function sameAs(self $other): bool
    {
        $mine = $this->contents;
        $theirs = $other->contents;
        sort($mine);
        sort($theirs);

        return $this->key() === $other->key() && $this->ttl === $other->ttl && $mine === $theirs;
    }
}
