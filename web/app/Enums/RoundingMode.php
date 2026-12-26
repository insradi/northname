<?php

namespace App\Enums;

use App\Enums\Concerns\HasHeadlineLabel;
use Filament\Support\Contracts\HasLabel;

enum RoundingMode: string implements HasLabel
{
    use HasHeadlineLabel;

    case None = 'none';
    case EndsIn99 = 'ends_99';
    case WholeEuro = 'whole_euro';
}
