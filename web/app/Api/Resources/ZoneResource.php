<?php

namespace App\Api\Resources;

use App\Dns\DnsZones;
use App\Dns\Records\RecordDraft;
use App\Dns\Templates\Template;
use App\Dns\Templates\TemplatePlan;
use App\Dns\Templates\TemplateTexts;
use App\Dns\Templates\TemplateVariable;
use App\Enums\DnsZoneStatus;
use App\Forwarding\ForwardDraft;
use App\Models\DnsRecord;
use App\Models\DnsZone;
use App\Models\DnsZoneChange;
use App\Models\Domain;

/**
 * Zones, their records, history and templates (Shapes: Zone, Record, ZoneChange, Template, TemplateResult).
 */
final class ZoneResource
{
    /**
     * @return array<string, mixed>
     */
    public static function of(DnsZone $zone): array
    {
        $domain = $zone->domain;

        return [
            'domain' => (string) $zone->getAttribute('name'),
            'status' => match (true) {
                $zone->status === DnsZoneStatus::Deleting => 'deleting',
                $zone->isPublished() => 'published',
                default => 'publishing',
            },
            'in_use' => $domain instanceof Domain && DnsZones::usesNorthnameDns($domain),
            'nameservers' => DnsZones::nameservers(),
            'dnssec' => $zone->dnssec_state->value,
            'records' => (int) ($zone->getAttribute('records_count') ?? $zone->records()->count()),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function record(DnsRecord $record): array
    {
        return ['id' => $record->id] + self::draft(RecordDraft::fromRecord($record));
    }

    /**
     * @return array<string, mixed>
     */
    public static function change(DnsZoneChange $change): array
    {
        $details = is_array($change->details) ? $change->details : [];
        $forwards = fn (ForwardDraft $forward): array => ['name' => $forward->name, 'target' => $forward->target];

        return [
            'id' => (string) $change->getAttribute('uuid'),
            'kind' => $change->kind->value,
            'at' => Moment::of($change->getAttribute('created_at')) ?? Moment::now(),
            // Who changed it before the domain moved here is nobody's business any more (P66).
            'by' => $change->before_move ? null : $change->user?->name,
            'service' => $details['service'] ?? null,
            'removed' => array_map(self::draft(...), $change->beforeRecords()),
            'added' => array_map(self::draft(...), $change->afterRecords()),
            'forwarding_ended' => array_map($forwards, $change->beforeForwards()),
            'forwarding_begun' => array_map($forwards, $change->afterForwards()),
            'undoes' => $change->undoes?->getAttribute('uuid'),
            'undone' => $change->isUndone(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function template(Template $template): array
    {
        return [
            'id' => $template->serviceId,
            'name' => $template->serviceName,
            'category' => (string) $template->category?->value,
            'about' => TemplateTexts::description($template),
            'docs_url' => $template->docsUrl,
            'needs_host' => $template->hostRequired,
            'variables' => array_values(array_map(fn (TemplateVariable $variable): array => [
                'name' => $variable->name,
                'label' => TemplateTexts::label($template, $variable),
                'optional' => $variable->optional || $variable->default !== null,
                'options' => $variable->options,
                'example' => $variable->example,
            ], $template->variables)),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function result(TemplatePlan $plan, ?DnsZoneChange $change): array
    {
        return [
            'applied' => $change !== null,
            'added' => array_map(self::draft(...), $plan->adds),
            'removed' => array_map(self::draft(...), $plan->removes),
            'unchanged' => array_map(self::draft(...), $plan->unchanged),
            'fingerprint' => $plan->fingerprint(),
            'change_id' => $change?->getAttribute('uuid'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function draft(RecordDraft $record): array
    {
        return ['name' => $record->name, 'type' => $record->type->value, 'value' => $record->content, 'ttl' => $record->ttl];
    }
}
