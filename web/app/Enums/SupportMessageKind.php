<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/**
 * Who a message in a support request is from (P58): the customer, our answer, or a note only staff ever see.
 */
enum SupportMessageKind: string implements HasColor, HasLabel
{
    case Customer = 'customer';
    case Staff = 'staff';
    case Note = 'note';

    public function getLabel(): string
    {
        return match ($this) {
            self::Customer => 'Customer',
            self::Staff => 'Our answer',
            self::Note => 'Internal note',
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Customer => 'info',
            self::Staff => 'success',
            self::Note => 'warning',
        };
    }
}
