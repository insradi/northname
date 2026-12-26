<?php

namespace App\Enums;

use App\Enums\Concerns\HasHeadlineLabel;
use Filament\Support\Contracts\HasLabel;

enum ContactType: string implements HasLabel
{
    use HasHeadlineLabel;

    case Person = 'person';
    case Organization = 'organization';
}
