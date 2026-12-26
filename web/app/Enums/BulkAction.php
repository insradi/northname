<?php

namespace App\Enums;

use App\Enums\Concerns\HasHeadlineLabel;
use Filament\Support\Contracts\HasLabel;

/**
 * What a customer can do to many domains at once (P66).
 */
enum BulkAction: string implements HasLabel
{
    use HasHeadlineLabel;

    case Renew = 'renew';
    case AutoRenewOn = 'auto_renew_on';
    case AutoRenewOff = 'auto_renew_off';
    case Nameservers = 'nameservers';
    case Template = 'template';
    case Lock = 'lock';
    case Unlock = 'unlock';
    case Move = 'move';

    /**
     * The same people may do it to many domains as may do it to one.
     */
    public function allowedTo(?AccountRole $role): bool
    {
        return $role !== null && match ($this) {
            self::Renew, self::AutoRenewOn, self::AutoRenewOff => $role->managesMoney(),
            self::Nameservers, self::Template, self::Lock, self::Unlock => $role->managesDomains(),
            self::Move => $role->managesTeam(),
        };
    }

    /**
     * Whether it could hand a domain to somebody else, so that an account's change delay holds it (P49). A move is held on
     * its own (DomainMoves).
     */
    public function isSensitive(): bool
    {
        return $this === self::Nameservers || $this === self::Unlock;
    }
}
