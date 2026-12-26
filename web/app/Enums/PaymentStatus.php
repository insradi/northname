<?php

namespace App\Enums;

use App\Enums\Concerns\HasHeadlineLabel;
use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

enum PaymentStatus: string implements HasColor, HasLabel
{
    use HasHeadlineLabel;

    case Pending = 'pending';
    case Completed = 'completed';
    case Failed = 'failed';
    case PartiallyRefunded = 'partially_refunded';
    case Refunded = 'refunded';
    case Reversed = 'reversed';

    public function getColor(): string
    {
        return match ($this) {
            self::Completed => 'success',
            self::Pending, self::PartiallyRefunded => 'warning',
            self::Failed, self::Reversed => 'danger',
            self::Refunded => 'gray',
        };
    }
}
