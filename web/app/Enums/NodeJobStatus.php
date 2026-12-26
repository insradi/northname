<?php

namespace App\Enums;

use App\Enums\Concerns\HasHeadlineLabel;
use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

enum NodeJobStatus: string implements HasColor, HasLabel
{
    use HasHeadlineLabel;

    case Pending = 'pending';
    case Leased = 'leased';
    case Completed = 'completed';
    case Failed = 'failed';
    case Expired = 'expired';

    public function isFinished(): bool
    {
        return $this === self::Completed || $this === self::Failed || $this === self::Expired;
    }

    public function getColor(): string
    {
        return match ($this) {
            self::Completed => 'success',
            self::Leased => 'info',
            self::Expired => 'warning',
            self::Failed => 'danger',
            self::Pending => 'gray',
        };
    }
}
