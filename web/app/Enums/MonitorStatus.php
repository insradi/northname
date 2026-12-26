<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/**
 * A monitoring check's answer (P04). Only "failing" alerts by email; "warning" and "unknown" show in the admin. A check
 * that couldn't find out says unknown: never the alarming guess.
 */
enum MonitorStatus: string implements HasColor, HasLabel
{
    case Ok = 'ok';
    case Warning = 'warning';
    case Failing = 'failing';
    case Unknown = 'unknown';

    public function getLabel(): string
    {
        return match ($this) {
            self::Ok => 'OK',
            self::Warning => 'Warning',
            self::Failing => 'Failing',
            self::Unknown => 'Unknown',
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Ok => 'success',
            self::Warning => 'warning',
            self::Failing => 'danger',
            self::Unknown => 'gray',
        };
    }
}
