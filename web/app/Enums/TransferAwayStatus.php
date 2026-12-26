<?php

namespace App\Enums;

use App\Enums\Concerns\HasHeadlineLabel;
use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/**
 * Where a request to move a domain to another registrar stands (P49). Only a pending one can be denied.
 */
enum TransferAwayStatus: string implements HasColor, HasLabel
{
    use HasHeadlineLabel;

    case Pending = 'pending';
    case Denying = 'denying';
    case Denied = 'denied';
    case Approved = 'approved';
    case Completed = 'completed';
    case Closed = 'closed';

    /**
     * Still followed with the registry: the transfer may yet go through.
     *
     * @return list<self>
     */
    public static function open(): array
    {
        return [self::Pending, self::Denying, self::Approved];
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Denied => 'success',
            self::Denying => 'info',
            self::Pending => 'warning',
            self::Approved, self::Completed => 'danger',
            self::Closed => 'gray',
        };
    }
}
