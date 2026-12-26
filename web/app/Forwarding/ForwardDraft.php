<?php

namespace App\Forwarding;

use App\Models\WebForward;

/**
 * Where a name's visitors are sent (P61), as the zone's history keeps it beside the records, so that undoing a change
 * brings back exactly what was there.
 */
final readonly class ForwardDraft
{
    /**
     * @param  string  $name  Relative to the domain, "@" for the domain itself
     * @param  string  $target  Checked and escaped (ForwardTarget)
     */
    public function __construct(
        public string $name,
        public string $target,
        public bool $permanent,
        public bool $keepPath,
    ) {}

    public static function fromForward(WebForward $forward): self
    {
        return new self($forward->name, $forward->target, $forward->permanent, $forward->keep_path);
    }

    /**
     * As a change stored it; null when it isn't one.
     */
    public static function fromArray(mixed $value): ?self
    {
        if (! is_array($value) || ! is_string($value['name'] ?? null) || ! is_string($value['target'] ?? null)) {
            return null;
        }

        return new self($value['name'], $value['target'], ($value['permanent'] ?? null) !== false, ($value['keep_path'] ?? null) !== false);
    }

    public function sameAs(self $other): bool
    {
        return $this->toArray() === $other->toArray();
    }

    /**
     * @return array{name: string, target: string, permanent: bool, keep_path: bool}
     */
    public function toArray(): array
    {
        return ['name' => $this->name, 'target' => $this->target, 'permanent' => $this->permanent, 'keep_path' => $this->keepPath];
    }
}
