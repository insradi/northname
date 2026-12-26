<?php

namespace App\Support;

use App\Enums\StaffAbility;
use App\Enums\StaffRole;
use App\Models\User;
use Closure;

/**
 * The one place that answers "may this staff member do that?" (P55). Customers and guests may do nothing here.
 */
final class StaffAccess
{
    public static function role(?User $user = null): ?StaffRole
    {
        $user ??= auth()->user();

        if (! $user instanceof User || ! $user->is_staff) {
            return null;
        }

        return $user->staff_role ?? StaffRole::ReadOnly;
    }

    public static function allows(StaffAbility $ability, ?User $user = null): bool
    {
        return self::role($user)?->allows($ability) ?? false;
    }

    /**
     * For Filament's `authorize()`: asked each time the action is shown or run, as whoever is signed in then.
     */
    public static function to(StaffAbility $ability): Closure
    {
        return fn (): bool => self::allows($ability);
    }
}
