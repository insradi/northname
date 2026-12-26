<?php

namespace App\Enums;

use App\Enums\Concerns\HasHeadlineLabel;
use Filament\Support\Contracts\HasLabel;

enum RegistryOperationType: string implements HasLabel
{
    use HasHeadlineLabel;

    case Check = 'check';
    case Register = 'register';
    case Renew = 'renew';
    case Transfer = 'transfer';
    case TransferStatus = 'transfer_status';
    case Info = 'info';
    case SetNameservers = 'set_nameservers';
    case SetContacts = 'set_contacts';
    case AddDs = 'add_ds';
    case RemoveDs = 'remove_ds';
    case SetLock = 'set_lock';
    case AuthCode = 'auth_code';
    case Sync = 'sync';
    // Transfers away (P49), only for registries that report and deny them (App\Registry\TransfersAway).
    case TransferAwayStatus = 'transfer_away_status';
    case DenyTransferAway = 'deny_transfer_away';
    // Bringing a domain back from redemption, with a year's renewal (P42).
    case Restore = 'restore';
    // Putting a domain on hold (clientHold) for abuse and taking it off (P48), only for registries that can
    // (App\Registry\HoldsDomains).
    case SetHold = 'set_hold';
    // Making somebody else the holder (P66): App\Portfolio\HolderChanges.
    case ChangeHolder = 'change_holder';
    // Keeping the holder out of the public record, or showing them there (P67), only for registries that let us
    // (App\Registry\HidesHolders).
    case SetPrivacy = 'set_privacy';
}
