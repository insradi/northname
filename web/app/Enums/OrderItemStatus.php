<?php

namespace App\Enums;

use App\Enums\Concerns\HasHeadlineLabel;
use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

enum OrderItemStatus: string implements HasColor, HasLabel
{
    use HasHeadlineLabel;

    case Pending = 'pending';
    case Provisioning = 'provisioning';
    case Completed = 'completed';
    case Failed = 'failed';
    case Refunded = 'refunded';
    case Cancelled = 'cancelled';

    public function getColor(): string
    {
        return match ($this) {
            self::Completed => 'success',
            self::Provisioning => 'info',
            self::Pending => 'warning',
            self::Failed => 'danger',
            self::Refunded, self::Cancelled => 'gray',
        };
    }
}
