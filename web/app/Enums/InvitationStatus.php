<?php

namespace App\Enums;

use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/**
 * What has become of an invitation (P71).
 */
enum InvitationStatus: string implements HasColor, HasLabel
{
    /** The account is open; no order of its counts yet. */
    case Waiting = 'waiting';

    /** An order counts, but a person has to look whether it is one and the same customer. */
    case Review = 'review';

    case Paid = 'paid';
    case Refused = 'refused';

    /** Nothing came of it in time. */
    case Ended = 'ended';

    public function getLabel(): string
    {
        return match ($this) {
            self::Waiting => 'No order that counts yet',
            self::Review => 'Needs a look',
            self::Paid => 'Credit given',
            self::Refused => 'Doesn’t count',
            self::Ended => 'Came to nothing',
        };
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Waiting => 'info',
            self::Review => 'warning',
            self::Paid => 'success',
            self::Refused, self::Ended => 'gray',
        };
    }
}
