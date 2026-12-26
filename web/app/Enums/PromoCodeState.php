<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/**
 * Whether a promo code can be used now (P71).
 */
enum PromoCodeState: string implements HasColor, HasLabel
{
    case Open = 'open';
    case NotYet = 'not_yet';
    case Ended = 'ended';
    case UsedUp = 'used_up';
    case Off = 'off';

    public function getLabel(): string
    {
        return match ($this) {
            self::Open => 'In use',
            self::NotYet => 'Not started',
            self::Ended => 'Ended',
            self::UsedUp => 'Used up',
            self::Off => 'Switched off',
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Open => 'success',
            self::NotYet => 'info',
            self::Ended, self::UsedUp, self::Off => 'gray',
        };
    }
}
