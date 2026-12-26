<?php

namespace App\Enums;

use App\Enums\Concerns\HasHeadlineLabel;
use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

/**
 * Where an imported Domain Connect template stands (P63): services can use it only once staff have approved it.
 */
enum DomainConnectTemplateStatus: string implements HasColor, HasLabel
{
    use HasHeadlineLabel;

    case Pending = 'pending';
    case Approved = 'approved';
    case Disabled = 'disabled';

    public function getColor(): string
    {
        return match ($this) {
            self::Approved => 'success',
            self::Pending => 'warning',
            self::Disabled => 'gray',
        };
    }
}
