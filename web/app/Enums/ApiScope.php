<?php

namespace App\Enums;

/**
 * What a token of the customer API may do (P74). A token can never do more than the member who made it: their role in the
 * account is asked at every call too.
 */
enum ApiScope: string
{
    case DomainsRead = 'domains:read';
    case DomainsWrite = 'domains:write';
    /** Hands a domain over to whoever reads it, so it is never ticked for anybody, and every use is emailed to the owners. */
    case TransferKey = 'domains:transfer-key';
    case DnsRead = 'dns:read';
    case DnsWrite = 'dns:write';
    case OrdersWrite = 'orders:write';
    case BillingRead = 'billing:read';

    /**
     * What it allows, in the reader's language.
     */
    public function label(): string
    {
        return match ($this) {
            self::DomainsRead => __('See domains, holders and prices, and check whether names are free'),
            self::DomainsWrite => __('Change nameservers, DS records, the transfer lock, automatic renewal, WHOIS privacy and holder details'),
            self::TransferKey => __('Read transfer keys, with which a domain can be moved to another registrar'),
            self::DnsRead => __('See DNS zones, their records and their history'),
            self::DnsWrite => __('Change DNS zones and their records'),
            self::OrdersWrite => __('Register, renew and move domains here, paid from account credit'),
            self::BillingRead => __('See orders, invoices and account credit'),
        };
    }

    /**
     * Whether a member with this role could use it at all.
     */
    public function allowedTo(AccountRole $role): bool
    {
        return match ($this) {
            self::DomainsRead, self::DomainsWrite, self::DnsRead, self::BillingRead => true,
            self::TransferKey, self::DnsWrite => $role->managesDomains(),
            self::OrdersWrite => $role->managesMoney(),
        };
    }
}
