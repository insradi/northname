<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * Whose accounts a notice goes to (P56).
 */
enum CustomerNoticeAudience: string implements HasLabel
{
    case Everybody = 'everybody';
    case WithDomains = 'with_domains';

    /** Accounts with a domain at some of the registries: when something is wrong with one of them. */
    case Registries = 'registries';

    /** Accounts that have one of these domains: the customers an incident concerns. */
    case Listed = 'listed';

    /** Nobody by email: it only stands on the site. */
    case Site = 'site';

    public function getLabel(): string
    {
        return match ($this) {
            self::Everybody => 'Every account',
            self::WithDomains => 'Accounts with a domain',
            self::Registries => 'Accounts with a domain at certain registries',
            self::Listed => 'Only the accounts that have these domains',
            self::Site => 'Nobody by email, only on the site',
        };
    }

    /**
     * Whether it is a rule, which new accounts can fall under later, and not a list.
     */
    public function isOpen(): bool
    {
        return in_array($this, [self::Everybody, self::WithDomains, self::Registries], true);
    }
}
