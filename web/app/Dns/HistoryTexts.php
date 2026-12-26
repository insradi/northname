<?php

namespace App\Dns;

use App\Enums\DnsChangeKind;
use App\Forwarding\ForwardTarget;
use App\Models\DnsZoneChange;
use App\Models\User;
use App\Support\Brand;

/**
 * How a zone change reads in its history (P64), in the reader's language.
 */
final class HistoryTexts
{
    public static function kind(DnsZoneChange $change): string
    {
        $service = is_string($change->details['service'] ?? null) ? $change->details['service'] : '';
        $hosts = is_string($change->details['hosts'] ?? null) ? $change->details['hosts'] : '';
        $target = is_string($change->details['target'] ?? null) ? ForwardTarget::readable($change->details['target']) : '';

        return match ($change->kind) {
            DnsChangeKind::ZoneCreated => __('Zone set up with the default records'),
            DnsChangeKind::RecordAdded => __('Record added'),
            DnsChangeKind::RecordChanged => __('Record changed'),
            DnsChangeKind::RecordRemoved => __('Record removed'),
            DnsChangeKind::TemplateApplied => __(':service set up', ['service' => $service]),
            DnsChangeKind::TemplateUndone => __(':service undone', ['service' => $service]),
            DnsChangeKind::ChangeUndone => __('Change undone'),
            DnsChangeKind::ForwardingOn => __('Visitors of :names are sent to :target', ['names' => $hosts, 'target' => $target]),
            DnsChangeKind::ForwardingOff => __('Web forwarding of :names switched off', ['names' => $hosts]),
        };
    }

    /**
     * Who made the change: a member of the account by name, or the shop for what it did by itself. The people of an account
     * the domain was in before (P66) aren't named.
     */
    public static function who(DnsZoneChange $change): string
    {
        $user = $change->user;

        return match (true) {
            $change->before_move => __('Before the domain came to this account'),
            $user instanceof User => (string) $user->name,
            default => Brand::name(),
        };
    }
}
