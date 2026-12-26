<?php

namespace App\Policies;

use App\Enums\StaffAbility;
use App\Models\User;
use App\Support\StaffAccess;
use Illuminate\Database\Eloquent\Model;

/**
 * For admin records every staff member may read and only some roles may change (P55). Filament asks these for its
 * own create, edit and delete actions and for the resource's can*() methods alike.
 */
abstract class StaffPolicy
{
    /** The ability that may create, change and delete. */
    abstract protected function ability(): StaffAbility;

    public function viewAny(User $user): bool
    {
        return StaffAccess::allows(StaffAbility::View, $user);
    }

    public function view(User $user, Model $record): bool
    {
        return StaffAccess::allows(StaffAbility::View, $user);
    }

    public function create(User $user): bool
    {
        return StaffAccess::allows($this->ability(), $user);
    }

    public function update(User $user, Model $record): bool
    {
        return StaffAccess::allows($this->ability(), $user);
    }

    public function delete(User $user, Model $record): bool
    {
        return StaffAccess::allows($this->ability(), $user);
    }

    public function deleteAny(User $user): bool
    {
        return StaffAccess::allows($this->ability(), $user);
    }
}
