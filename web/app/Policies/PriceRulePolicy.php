<?php

namespace App\Policies;

use App\Enums\StaffAbility;

class PriceRulePolicy extends StaffPolicy
{
    protected function ability(): StaffAbility
    {
        return StaffAbility::Configure;
    }
}
