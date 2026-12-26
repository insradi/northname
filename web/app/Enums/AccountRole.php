<?php

namespace App\Enums;

enum AccountRole: string
{
    case Owner = 'owner';
    case Billing = 'billing';
    case Technical = 'technical';

    /**
     * Nameservers, DNSSEC, the transfer lock and transfer codes (P40).
     */
    public function managesDomains(): bool
    {
        return $this === self::Owner || $this === self::Technical;
    }

    /**
     * Renewals, automatic renewal, account credit and billing details: anything that spends or bills money.
     */
    public function managesMoney(): bool
    {
        return $this === self::Owner || $this === self::Billing;
    }

    /**
     * Who else is in the account.
     */
    public function managesTeam(): bool
    {
        return $this === self::Owner;
    }

    public function label(): string
    {
        return match ($this) {
            self::Owner => __('Owner'),
            self::Billing => __('Billing'),
            self::Technical => __('Technical'),
        };
    }
}
