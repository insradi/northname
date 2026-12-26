<?php

namespace App\Enums;

use App\Enums\Concerns\HasHeadlineLabel;
use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

enum DomainStatus: string implements HasColor, HasLabel
{
    use HasHeadlineLabel;

    case PendingPayment = 'pending_payment';
    case Provisioning = 'provisioning';
    case Active = 'active';
    case TransferPending = 'transfer_pending';
    case Expired = 'expired';
    case Redemption = 'redemption';
    case TransferredOut = 'transferred_out';
    case Deleted = 'deleted';
    case Failed = 'failed';

    public function getColor(): string
    {
        return match ($this) {
            self::Active => 'success',
            self::Provisioning, self::TransferPending => 'info',
            self::Expired => 'warning',
            self::Redemption, self::Failed => 'danger',
            self::PendingPayment, self::TransferredOut, self::Deleted => 'gray',
        };
    }
}
