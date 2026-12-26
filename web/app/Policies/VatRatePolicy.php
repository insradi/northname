<?php

namespace App\Policies;

use App\Enums\StaffAbility;

class VatRatePolicy extends StaffPolicy
{
    protected function ability(): StaffAbility
    {
        return StaffAbility::Configure;
    }
}
