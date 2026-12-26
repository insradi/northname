<?php

namespace App\Enums;

use App\Enums\Concerns\HasHeadlineLabel;
use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/**
 * Where a change of a domain's holder stands (P66).
 */
enum HolderChangeStatus: string implements HasColor, HasLabel
{
    use HasHeadlineLabel;

    /** Waits for the account's owners (the change delay, P49). */
    case Held = 'held';

    /** With the registry, or with staff where the registry's work is done by hand. */
    case Asked = 'asked';

    /** The registry has emailed the present holder a key, and waits for it. */
    case NeedsKey = 'needs_key';
    case Done = 'done';
    case Failed = 'failed';
    case Cancelled = 'cancelled';

    /** @var list<self> Not over yet */
    public const OPEN = [self::Held, self::Asked, self::NeedsKey];

    public function isOpen(): bool
    {
        return in_array($this, self::OPEN, true);
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Done => 'success',
            self::Asked => 'info',
            self::Held, self::NeedsKey => 'warning',
            self::Failed => 'danger',
            self::Cancelled => 'gray',
        };
    }
}
