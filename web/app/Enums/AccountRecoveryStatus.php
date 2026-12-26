<?php

namespace App\Enums;

use App\Enums\Concerns\HasHeadlineLabel;
use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

enum AccountRecoveryStatus: string implements HasColor, HasLabel
{
    use HasHeadlineLabel;

    case Waiting = 'waiting';
    case Completed = 'completed';
    case Cancelled = 'cancelled';

    public function getColor(): string
    {
        return match ($this) {
            self::Completed => 'success',
            self::Waiting => 'warning',
            self::Cancelled => 'gray',
        };
    }
}
