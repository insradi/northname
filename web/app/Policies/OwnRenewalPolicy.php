<?php

namespace App\Policies;

use App\Enums\OwnRenewalSource;
use App\Enums\StaffAbility;
use App\Models\OwnRenewal;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/**
 * Our renewals (P55): staff with the ability change what staff entered; rows found automatically are read-only.
 */
class OwnRenewalPolicy extends StaffPolicy
{
    protected function ability(): StaffAbility
    {
        return StaffAbility::ManageOwnRenewals;
    }

    public function update(User $user, Model $record): bool
    {
        return $record instanceof OwnRenewal && $record->source === OwnRenewalSource::Staff && parent::update($user, $record);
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
