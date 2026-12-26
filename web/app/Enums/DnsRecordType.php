<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * The record types customers can add to a zone on Northname DNS (P41). SOA and the zone's own NS records are
 * Northname's, and the DNSSEC types are made by the signer, so none of those are here. NS is only for delegating a
 * name below the zone to other nameservers.
 */
enum DnsRecordType: string implements HasLabel
{
    case A = 'A';
    case AAAA = 'AAAA';
    case CNAME = 'CNAME';
    case MX = 'MX';
    case TXT = 'TXT';
    case SRV = 'SRV';
    case CAA = 'CAA';
    case NS = 'NS';
    case TLSA = 'TLSA';

    public function getLabel(): string
    {
        return $this->value;
    }
}
