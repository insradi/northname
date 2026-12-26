<?php

namespace App\Enums;

use App\Enums\Concerns\HasHeadlineLabel;
use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/**
 * A difference found by reconciliation (P43): open until staff accept the registry's value or dismiss it, or until
 * a later check finds the two agree again (resolved).
 */
enum DriftStatus: string implements HasColor, HasLabel
{
    use HasHeadlineLabel;

    case Open = 'open';
    case Accepted = 'accepted';
    case Dismissed = 'dismissed';
    case Resolved = 'resolved';

    public function getColor(): string
    {
        return match ($this) {
            self::Accepted, self::Resolved => 'success',
            self::Open => 'warning',
            self::Dismissed => 'gray',
        };
    }
}
