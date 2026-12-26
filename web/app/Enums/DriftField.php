<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * What a difference between a registry and Northname's record is about (P43). Admin-facing: English only.
 */
enum DriftField: string implements HasLabel
{
    /** Northname has the domain, the registry account doesn't. */
    case Missing = 'missing';

    /** The registry account has a domain Northname doesn't know. */
    case Unknown = 'unknown';

    case Expiry = 'expiry';
    case Status = 'status';
    case Nameservers = 'nameservers';
    case Ds = 'ds';
    case Lock = 'lock';

    /** Whether the public record hides the holder (P67). */
    case Privacy = 'privacy';

    /** The registry renews the domain on its own, which Northname never wants: renewals are paid first (P42). */
    case AutoRenew = 'auto_renew';

    public function getLabel(): string
    {
        return match ($this) {
            self::Missing => 'Not in the registry account',
            self::Unknown => 'Not in Northname',
            self::Expiry => 'Expiry date',
            self::Status => 'Status',
            self::Nameservers => 'Nameservers',
            self::Ds => 'DS records',
            self::Lock => 'Transfer lock',
            self::Privacy => 'WHOIS privacy',
            self::AutoRenew => 'Renewed by the registry',
        };
    }

    /**
     * Whether "accept the registry's value" means anything: Northname can't import a domain it doesn't know, and a
     * registry renewing on its own has to be switched off there.
     */
    public function acceptable(): bool
    {
        return $this !== self::Unknown && $this !== self::AutoRenew;
    }
}
