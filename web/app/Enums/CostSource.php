<?php

namespace App\Enums;

use App\Enums\Concerns\HasHeadlineLabel;
use Filament\Support\Contracts\HasLabel;

enum CostSource: string implements HasLabel
{
    use HasHeadlineLabel;

    case Manual = 'manual';
    case DynadotSync = 'dynadot_sync';
    case OvhSync = 'ovh_sync';
}
