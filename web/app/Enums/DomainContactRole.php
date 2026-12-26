<?php

namespace App\Enums;

use App\Enums\Concerns\HasHeadlineLabel;
use Filament\Support\Contracts\HasLabel;

enum DomainContactRole: string implements HasLabel
{
    use HasHeadlineLabel;

    case Registrant = 'registrant';
    case Admin = 'admin';
    case Tech = 'tech';
    case Billing = 'billing';
}
