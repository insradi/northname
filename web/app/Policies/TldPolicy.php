<?php

namespace App\Policies;

use App\Enums\StaffAbility;

class TldPolicy extends StaffPolicy
{
    protected function ability(): StaffAbility
    {
        return StaffAbility::Configure;
    }
}
