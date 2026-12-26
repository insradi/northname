<?php

namespace App\Enums;

use App\Enums\Concerns\HasHeadlineLabel;
use Filament\Support\Contracts\HasColor;
use Filament\Support\Contracts\HasLabel;

enum InvoiceStatus: string implements HasColor, HasLabel
{
    use HasHeadlineLabel;

    case Issued = 'issued';
    case PartiallyCredited = 'partially_credited';
    case Credited = 'credited';

    public function getColor(): string
    {
        return match ($this) {
            self::Issued => 'success',
            self::PartiallyCredited => 'warning',
            self::Credited => 'gray',
        };
    }
}
