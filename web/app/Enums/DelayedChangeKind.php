<?php

namespace App\Enums;

use App\Enums\Concerns\HasHeadlineLabel;
use Filament\Support\Contracts\HasLabel;

/**
 * The changes an account with the change delay on holds back for its owners (P49): each one could hand the account or
 * a domain to someone else.
 */
enum DelayedChangeKind: string implements HasLabel
{
    use HasHeadlineLabel;

    case Nameservers = 'nameservers';
    case TransferCode = 'transfer_code';
    case Unlock = 'unlock';
    case RemoveMember = 'remove_member';
    case DemoteOwner = 'demote_owner';
    case ChangeDelayOff = 'change_delay_off';
    // A new holder, domains for another account, and one change to many domains (P66).
    case Holder = 'holder';
    case MoveDomains = 'move_domains';
    case Bulk = 'bulk';
}
