<?php

namespace App\Enums;

use App\Enums\Concerns\HasHeadlineLabel;
use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

enum OrderStatus: string implements HasColor, HasLabel
{
    use HasHeadlineLabel;

    case PendingPayment = 'pending_payment';
    case Paid = 'paid';
    case Provisioning = 'provisioning';
    case Completed = 'completed';
    case PartiallyFailed = 'partially_failed';
    case Failed = 'failed';
    case Cancelled = 'cancelled';
    case Expired = 'expired';

    public function getColor(): string
    {
        return match ($this) {
            self::Completed => 'success',
            self::Paid, self::Provisioning => 'info',
            self::PendingPayment, self::PartiallyFailed => 'warning',
            self::Failed => 'danger',
            self::Cancelled, self::Expired => 'gray',
        };
    }
}
