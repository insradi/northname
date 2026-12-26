<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/**
 * Where a row of "Our renewals" comes from (P55): found by `own-renewals:check`, or entered by staff.
 */
enum OwnRenewalSource: string implements HasColor, HasLabel
{
    case Detected = 'detected';
    case Staff = 'staff';

    public function getLabel(): string
    {
        return match ($this) {
            self::Detected => 'Found automatically',
            self::Staff => 'Entered by staff',
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Detected => 'info',
            self::Staff => 'gray',
        };
    }
}
