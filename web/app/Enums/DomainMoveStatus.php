<?php

namespace App\Enums;

use App\Enums\Concerns\HasHeadlineLabel;
use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/**
 * Where a move of domains to another account stands (P66).
 */
enum DomainMoveStatus: string implements HasColor, HasLabel
{
    use HasHeadlineLabel;

    /** Waits for the giving account's owners (the change delay, P49); the receiver hasn't heard of it. */
    case Held = 'held';

    /** The receiver has been asked. */
    case Offered = 'offered';
    case Accepted = 'accepted';
    case Declined = 'declined';
    case Cancelled = 'cancelled';
    case Expired = 'expired';

    public function isOpen(): bool
    {
        return $this === self::Held || $this === self::Offered;
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Accepted => 'success',
            self::Offered, self::Held => 'warning',
            self::Declined, self::Cancelled, self::Expired => 'gray',
        };
    }
}
