<?php

namespace App\Enums;

use App\Enums\Concerns\HasHeadlineLabel;
use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

enum DelayedChangeStatus: string implements HasColor, HasLabel
{
    use HasHeadlineLabel;

    case Waiting = 'waiting';
    case Applied = 'applied';
    case Cancelled = 'cancelled';
    case Failed = 'failed';

    public function getColor(): string
    {
        return match ($this) {
            self::Applied => 'success',
            self::Waiting => 'warning',
            self::Failed => 'danger',
            self::Cancelled => 'gray',
        };
    }
}
