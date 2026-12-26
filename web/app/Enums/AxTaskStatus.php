<?php

namespace App\Enums;

use App\Enums\Concerns\HasHeadlineLabel;
use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

enum AxTaskStatus: string implements HasColor, HasLabel
{
    use HasHeadlineLabel;

    case Open = 'open';
    case InProgress = 'in_progress';
    case Done = 'done';
    case Failed = 'failed';

    public function getColor(): string
    {
        return match ($this) {
            self::Done => 'success',
            self::InProgress => 'info',
            self::Open => 'warning',
            self::Failed => 'danger',
        };
    }
}
