<?php

namespace App\Policies;

use App\Enums\StaffAbility;

class TldCostPolicy extends StaffPolicy
{
    protected function ability(): StaffAbility
    {
        return StaffAbility::Configure;
    }
}
