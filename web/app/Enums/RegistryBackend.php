<?php

namespace App\Enums;

use App\Enums\Concerns\HasHeadlineLabel;
use Filament\Support\Contracts\HasLabel;

enum RegistryBackend: string implements HasLabel
{
    use HasHeadlineLabel;

    case FiEpp = 'fi_epp';
    case AxManual = 'ax_manual';
    case Dynadot = 'dynadot';

    /** OVH is the registry for .ovh and sells many other endings through the same API (P28). */
    case Ovh = 'ovh';
}
