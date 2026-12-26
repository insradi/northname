<?php

namespace App\Enums;

use App\Enums\Concerns\HasHeadlineLabel;
use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/**
 * Where a watched name is on its way from one holder to the next (P65), as the last look saw it. Customers read it
 * through App\NameWatch\WatchTexts.
 */
enum WatchStage: string implements HasColor, HasLabel
{
    use HasHeadlineLabel;

    /** Not looked at yet. */
    case New = 'new';

    /** Somebody has it. */
    case Taken = 'taken';

    /** Its time has run out, but its holder can still renew it. */
    case Expired = 'expired';

    /** Its registrar has given it up, and only its old holder can bring it back. */
    case Redemption = 'redemption';

    /** Nobody can bring it back any more: the registry removes it within days. */
    case Deleting = 'deleting';

    /** Nobody has it, yet the registry doesn't give it out. */
    case Withheld = 'withheld';

    /** Anyone may register it. */
    case Free = 'free';

    /**
     * On its way to being free, unless somebody still keeps it.
     */
    public function isLeaving(): bool
    {
        return in_array($this, [self::Expired, self::Redemption, self::Deleting], true);
    }

    public function getColor(): string
    {
        return match ($this) {
            self::New, self::Taken, self::Withheld => 'gray',
            self::Expired, self::Redemption => 'warning',
            self::Deleting => 'info',
            self::Free => 'success',
        };
    }
}
