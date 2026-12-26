<?php

namespace App\Enums;

use App\Enums\Concerns\HasHeadlineLabel;
use Filament\Support\Contracts\HasLabel;

enum PriceAction: string implements HasLabel
{
    use HasHeadlineLabel;

    case Register = 'register';
    case Renew = 'renew';
    case Transfer = 'transfer';
    case Restore = 'restore';
}
