<?php

namespace App\Enums;

use App\Enums\Concerns\HasHeadlineLabel;
use Filament\Support\Contracts\HasLabel;

enum NodeJobKind: string implements HasLabel
{
    use HasHeadlineLabel;

    /** A Traficom EPP command. */
    case Epp = 'epp';

    /** A configuration change for the worker, e.g. a sealed secret. */
    case Config = 'config';
}
