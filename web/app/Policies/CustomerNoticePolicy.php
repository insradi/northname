<?php

namespace App\Policies;

use App\Enums\StaffAbility;
use App\Models\CustomerNotice;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/**
 * Notices to every customer (P56): everybody reads them, owners write them. One that has been sent stays as it is.
 */
class CustomerNoticePolicy extends StaffPolicy
{
    protected function ability(): StaffAbility
    {
        return StaffAbility::NotifyCustomers;
    }

    public function update(User $user, Model $record): bool
    {
        return $record instanceof CustomerNotice && $record->isDraft() && parent::update($user, $record);
    }

    public function delete(User $user, Model $record): bool
    {
        return $this->update($user, $record);
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
