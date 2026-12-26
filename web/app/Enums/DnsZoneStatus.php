<?php

namespace App\Enums;

use App\Enums\Concerns\HasHeadlineLabel;
use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/**
 * A zone on Northname DNS (P41): hosted, or on its way out (the provider deletes it, then the row goes).
 */
enum DnsZoneStatus: string implements HasColor, HasLabel
{
    use HasHeadlineLabel;

    case Active = 'active';
    case Deleting = 'deleting';

    public function getColor(): string
    {
        return match ($this) {
            self::Active => 'success',
            self::Deleting => 'gray',
        };
    }
}
