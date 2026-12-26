<?php

namespace App\Providers;

use App\Enums\StaffAbility;
use App\Models\User;
use App\Support\StaffAccess;
use Illuminate\Support\Facades\Gate;
use Laravel\Horizon\HorizonApplicationServiceProvider;

class HorizonServiceProvider extends HorizonApplicationServiceProvider
{
    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        parent::boot();
    }

    /**
     * Register the Horizon gate: only staff who have finished two-factor set-up in the admin panel.
     */
    protected function gate(): void
    {
        Gate::define('viewHorizon', function (?User $user = null): bool {
            // Horizon can retry any failed job, so it is for staff who may configure (P55).
            return $user !== null && $user->is_staff && $user->hasStaffMultiFactor()
                && StaffAccess::allows(StaffAbility::Configure, $user);
        });
    }
}
