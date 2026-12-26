<?php

namespace App\Enums;

use App\Enums\Concerns\HasHeadlineLabel;
use Filament\Support\Contracts\HasLabel;

enum VatScheme: string implements HasLabel
{
    use HasHeadlineLabel;

    /** VAT switched off, as for a seller who isn't registered for it. */
    case None = 'none';
    case Domestic = 'domestic';
    case ReverseCharge = 'reverse_charge';
    case Oss = 'oss';
    case NonEu = 'non_eu';
}
