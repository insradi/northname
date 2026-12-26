<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/**
 * Where an abuse report is (P48): waiting for someone to review it by its deadline, being handled, or closed.
 */
enum AbuseReportStatus: string implements HasColor, HasLabel
{
    case New = 'new';
    case Investigating = 'investigating';
    case Closed = 'closed';

    public function getLabel(): string
    {
        return match ($this) {
            self::New => 'To review',
            self::Investigating => 'Being handled',
            self::Closed => 'Closed',
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::New => 'warning',
            self::Investigating => 'info',
            self::Closed => 'gray',
        };
    }
}
