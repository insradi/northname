<?php

namespace App\Security;

use App\Enums\StaffRole;
use App\Models\User;
use App\Support\Audit;
use App\Support\StaffAccess;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Changing a staff member's role (P55, Admin → Security → Staff). Northname always keeps an owner. Audited.
 */
class StaffRoles
{
    /**
     * @throws ValidationException when it would leave Northname without an owner
     */
    public function change(User $member, StaffRole $role, User $by): void
    {
        DB::transaction(function () use ($member, $role, $by): void {
            $member = User::query()->whereKey($member->getKey())->where('is_staff', true)->lockForUpdate()->firstOrFail();
            $from = StaffAccess::role($member);

            if ($from === $role) {
                return;
            }

            if ($from === StaffRole::Owner) {
                $owners = User::query()->where('is_staff', true)->where('staff_role', StaffRole::Owner->value)->lockForUpdate()->count();

                if ($owners <= 1) {
                    throw ValidationException::withMessages(['role' => 'Northname must keep an owner: make someone else an owner first.']);
                }
            }

            $member->staff_role = $role;
            $member->save();

            Audit::record('staff.role_changed', $by, ['member' => $member->getKey(), 'from' => $from?->value, 'to' => $role->value]);
        });
    }
}
