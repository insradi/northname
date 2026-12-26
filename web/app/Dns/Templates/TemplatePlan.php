<?php

namespace App\Dns\Templates;

use App\Dns\Records\RecordDraft;

/**
 * What applying a template (P63) changes in a zone: the records it adds, the ones it removes because they are in the
 * way, and the ones it asks for that the zone already has. Worked out by TemplatePlanner; TemplateApplier makes it
 * so and keeps it, so it can be undone.
 */
final readonly class TemplatePlan
{
    /**
     * @param  string  $host  The name below the domain the template is applied to, "" for the domain itself
     * @param  array<string, string>  $values  The variables as used
     * @param  list<RecordDraft>  $adds
     * @param  list<RecordDraft>  $removes
     * @param  list<RecordDraft>  $unchanged
     */
    public function __construct(
        public Template $template,
        public string $zone,
        public string $host,
        public array $values,
        public array $adds,
        public array $removes,
        public array $unchanged,
    ) {}

    public function isEmpty(): bool
    {
        return $this->adds === [] && $this->removes === [];
    }

    /**
     * The name the template is applied to: the domain, or a name below it.
     */
    public function fqdn(): string
    {
        return $this->host === '' ? $this->zone : $this->host.'.'.$this->zone;
    }

    /**
     * Identifies exactly these changes, so a confirmation is refused when the zone changed after it was shown.
     */
    public function fingerprint(): string
    {
        return hash('sha256', (string) json_encode([
            array_map(fn (RecordDraft $record): array => $record->toArray(), $this->adds),
            array_map(fn (RecordDraft $record): array => $record->toArray(), $this->removes),
        ]));
    }

    /**
     * The changes as people read them: per name and type, what is there now and what is there after. A group with
     * nothing now is new; one with nothing after goes away.
     *
     * @return list<array{name: string, type: string, now: list<RecordDraft>, after: list<RecordDraft>}>
     */
    public function groups(): array
    {
        $groups = [];

        foreach ($this->removes as $record) {
            $key = $record->name.' '.$record->type->value;
            $groups[$key] ??= ['name' => $record->name, 'type' => $record->type->value, 'now' => [], 'after' => []];
            $groups[$key]['now'][] = $record;
        }

        foreach ($this->adds as $record) {
            $key = $record->name.' '.$record->type->value;
            $groups[$key] ??= ['name' => $record->name, 'type' => $record->type->value, 'now' => [], 'after' => []];
            $groups[$key]['after'][] = $record;
        }

        return array_values($groups);
    }
}
