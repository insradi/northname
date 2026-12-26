<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/**
 * How much a health check finding matters (P64). A domain's status is its worst finding; "unknown" means something
 * could not be checked this time, which is never reported as a fault. The labels are the admin's (P45); customers
 * read App\Health\HealthTexts.
 */
enum HealthSeverity: string implements HasColor, HasLabel
{
    case Ok = 'ok';
    case Info = 'info';
    case Unknown = 'unknown';
    case Warn = 'warn';
    case Bad = 'bad';

    public function rank(): int
    {
        return match ($this) {
            self::Ok => 0,
            self::Info => 1,
            self::Unknown => 2,
            self::Warn => 3,
            self::Bad => 4,
        };
    }

    public function getLabel(): string
    {
        return match ($this) {
            self::Ok => 'Healthy',
            self::Info => 'Note',
            self::Unknown => 'Not fully checked',
            self::Warn => 'Warning',
            self::Bad => 'Problem',
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Ok => 'success',
            self::Info => 'info',
            self::Unknown => 'gray',
            self::Warn => 'warning',
            self::Bad => 'danger',
        };
    }
}
