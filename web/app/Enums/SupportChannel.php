<?php

namespace App\Enums;

use Filament\Support\Contracts\HasLabel;

/**
 * How a support request or one of its messages reached us (P58): typed on our site (the client area, the public form
 * or the conversation link), sent by email, or entered by staff for the customer (a call, an email to another address).
 */
enum SupportChannel: string implements HasLabel
{
    case Web = 'web';
    case Email = 'email';
    case Staff = 'staff';

    public function getLabel(): string
    {
        return match ($this) {
            self::Web => 'Our site',
            self::Email => 'Email',
            self::Staff => 'Entered by staff',
        };
    }
}
