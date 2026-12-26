<?php

namespace App\Policies;

use App\Enums\StaffAbility;

/**
 * Canned replies (P58): everyone reads them; the staff who answer customers add, change and delete them.
 */
class CannedReplyPolicy extends StaffPolicy
{
    protected function ability(): StaffAbility
    {
        return StaffAbility::SupportCustomers;
    }
}
