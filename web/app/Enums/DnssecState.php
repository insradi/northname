<?php

namespace App\Enums;

use App\Enums\Concerns\HasHeadlineLabel;
use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/**
 * DNSSEC for a zone on Northname DNS (P41), in the order the steps happen (App\Dns\DnssecProgress).
 *
 * - Signing: the zone is signed or being signed; its DS record waits until ns1 and ns2 serve the key.
 * - Publishing: the DS record is on its way to the registry (a registry operation).
 * - On: the registry publishes the DS record.
 * - Unpublishing: the DS record is being removed at the registry, then resolvers get time to forget it before the
 *   zone is unsigned.
 * - Failed: the registry didn't take the DS record. The zone stays signed, which does no harm without it.
 */
enum DnssecState: string implements HasColor, HasLabel
{
    use HasHeadlineLabel;

    case Off = 'off';
    case Signing = 'signing';
    case Publishing = 'publishing';
    case On = 'on';
    case Unpublishing = 'unpublishing';
    case Failed = 'failed';

    /**
     * Whether a DS record for the zone may be at the registry, or on its way there. Nameservers must not move away
     * from Northname DNS meanwhile, or validating resolvers would call the domain bogus.
     */
    public function needsOurNameservers(): bool
    {
        return in_array($this, [self::Signing, self::Publishing, self::On, self::Unpublishing], true);
    }

    public function getColor(): string
    {
        return match ($this) {
            self::On => 'success',
            self::Signing, self::Publishing, self::Unpublishing => 'info',
            self::Failed => 'danger',
            self::Off => 'gray',
        };
    }
}
