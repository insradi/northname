<?php

namespace App\Enums;

use App\Enums\Concerns\HasHeadlineLabel;
use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

enum PaymentRequestStatus: string implements HasColor, HasLabel
{
    use HasHeadlineLabel;

    case Open = 'open';
    case Paid = 'paid';
    case Expired = 'expired';
    case Cancelled = 'cancelled';

    public function getColor(): string
    {
        return match ($this) {
            self::Paid => 'success',
            self::Open => 'warning',
            self::Expired, self::Cancelled => 'gray',
        };
    }
}
