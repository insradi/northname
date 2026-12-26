<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/**
 * How a drill went (P56).
 */
enum DrillResult: string implements HasColor, HasLabel
{
    case Worked = 'worked';
    case Trouble = 'trouble';
    case Failed = 'failed';

    public function getLabel(): string
    {
        return match ($this) {
            self::Worked => 'Worked',
            self::Trouble => 'Worked, with trouble',
            self::Failed => 'Did not work',
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Worked => 'success',
            self::Trouble => 'warning',
            self::Failed => 'danger',
        };
    }
}
