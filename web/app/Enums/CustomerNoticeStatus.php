<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/**
 * Where a notice to every customer stands (P56).
 */
enum CustomerNoticeStatus: string implements HasColor, HasLabel
{
    case Draft = 'draft';
    case Sending = 'sending';
    case Sent = 'sent';

    /** Staff stopped it before everybody had it. */
    case Stopped = 'stopped';

    public function getLabel(): string
    {
        return match ($this) {
            self::Draft => 'Draft',
            self::Sending => 'Being sent',
            self::Sent => 'Sent',
            self::Stopped => 'Stopped',
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Draft => 'gray',
            self::Sending => 'info',
            self::Sent => 'success',
            self::Stopped => 'warning',
        };
    }
}
