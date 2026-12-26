<?php

namespace App\Enums;

use App\Enums\Concerns\HasHeadlineLabel;
use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/**
 * One reconciliation run against one registry (P43). Skipped: the registry isn't set up in Settings.
 */
enum RegistryCheckStatus: string implements HasColor, HasLabel
{
    use HasHeadlineLabel;

    case Running = 'running';
    case Done = 'done';
    case Failed = 'failed';
    case Skipped = 'skipped';

    public function getColor(): string
    {
        return match ($this) {
            self::Done => 'success',
            self::Running => 'info',
            self::Failed => 'danger',
            self::Skipped => 'gray',
        };
    }
}
