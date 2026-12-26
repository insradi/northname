<?php

namespace App\Dns\Records;

use App\Enums\DnsRecordType;
use App\Models\DnsRecord;

/**
 * A record as it will be stored and published (P41), after RecordInput has checked what the customer typed. Also
 * what a template adds or removes (P63), kept on the application so it can be undone.
 */
final readonly class RecordDraft
{
    /**
     * @param  string  $name  Relative to the zone, "@" for the zone itself; ASCII, lower case
     * @param  string  $content  Exactly as the nameservers will publish it
     */
    public function __construct(
        public string $name,
        public DnsRecordType $type,
        public int $ttl,
        public string $content,
    ) {}

    public static function fromRecord(DnsRecord $record): self
    {
        return new self($record->name, $record->type, $record->ttl, $record->content);
    }

    /**
     * A record as an application stored it; null when it isn't one.
     */
    public static function fromArray(mixed $value): ?self
    {
        if (! is_array($value) || ! is_string($value['name'] ?? null) || ! is_string($value['type'] ?? null) || ! is_string($value['content'] ?? null)) {
            return null;
        }

        $type = DnsRecordType::tryFrom($value['type']);

        return $type === null ? null : new self($value['name'], $type, is_int($value['ttl'] ?? null) ? $value['ttl'] : 3600, $value['content']);
    }

    /**
     * The same record, whatever its TTL.
     */
    public function sameAs(self $other): bool
    {
        return $this->name === $other->name && $this->type === $other->type && $this->content === $other->content;
    }

    /**
     * @return array{name: string, type: string, ttl: int, content: string}
     */
    public function toArray(): array
    {
        return ['name' => $this->name, 'type' => $this->type->value, 'ttl' => $this->ttl, 'content' => $this->content];
    }
}
