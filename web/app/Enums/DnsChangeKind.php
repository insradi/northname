<?php

namespace App\Enums;

/**
 * What kind of change a DNS history entry is (P64). Labels are translated in App\Dns\History\HistoryTexts.
 */
enum DnsChangeKind: string
{
    case ZoneCreated = 'zone_created';
    case RecordAdded = 'record_added';
    case RecordChanged = 'record_changed';
    case RecordRemoved = 'record_removed';
    case TemplateApplied = 'template_applied';
    case TemplateUndone = 'template_undone';
    case ChangeUndone = 'change_undone';
    case ForwardingOn = 'forwarding_on';
    case ForwardingOff = 'forwarding_off';
}
