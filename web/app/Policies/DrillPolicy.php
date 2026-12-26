<?php

namespace App\Policies;

use App\Enums\StaffAbility;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/**
 * The record of drills (P56): everybody reads it, owners write in it, and nobody changes what was written.
 */
class DrillPolicy extends StaffPolicy
{
    protected function ability(): StaffAbility
    {
        return StaffAbility::Configure;
    }

    public function update(User $user, Model $record): bool
    {
        return false;
    }

    public function delete(User $user, Model $record): bool
    {
        return false;
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
