<?php

namespace App\Models;

use App\Enums\AccountRole;
use App\Enums\StaffRole;
use App\Support\Localization\Locales;
use Carbon\Carbon;
use Database\Factories\UserFactory;
use Filament\Auth\MultiFactor\App\Concerns\InteractsWithAppAuthentication;
use Filament\Auth\MultiFactor\App\Concerns\InteractsWithAppAuthenticationRecovery;
use Filament\Auth\MultiFactor\App\Contracts\HasAppAuthentication;
use Filament\Auth\MultiFactor\App\Contracts\HasAppAuthenticationRecovery;
use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Contracts\Translation\HasLocalePreference;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Fortify\TwoFactorAuthenticatable;
use Laravel\Sanctum\HasApiTokens;

/**
 * Customers sign in through Fortify (optional two-factor authentication).
 * Staff (`is_staff`) sign in only through the Filament panel at /admin, where two-factor authentication is required.
 * What they may change there is their `staff_role` (P55, App\Support\StaffAccess).
 *
 * A customer who closed their account (P57, App\Privacy\AccountClosing) can't sign in; the retention run anonymises
 * them a set time later.
 *
 * @property ?StaffRole $staff_role
 * @property bool $wants_admin_emails
 * @property ?Carbon $closed_at
 * @property ?Carbon $anonymised_at
 */
#[Fillable(['name', 'email', 'password', 'locale'])]
#[Hidden(['password', 'remember_token', 'two_factor_secret', 'two_factor_recovery_codes'])]
class User extends Authenticatable implements FilamentUser, HasAppAuthentication, HasAppAuthenticationRecovery, HasLocalePreference, MustVerifyEmail
{
    /** @use HasApiTokens<ApiToken> */
    use HasApiTokens;

    /** @use HasFactory<UserFactory> */
    use HasFactory, InteractsWithAppAuthentication, InteractsWithAppAuthenticationRecovery, Notifiable, TwoFactorAuthenticatable;

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_staff' => 'boolean',
            'staff_role' => StaffRole::class,
            'wants_admin_emails' => 'boolean',
            'two_factor_confirmed_at' => 'datetime',
            'last_login_at' => 'datetime',
            'closed_at' => 'datetime',
            'anonymised_at' => 'datetime',
        ];
    }

    public function isClosed(): bool
    {
        return $this->closed_at !== null;
    }

    public function canAccessPanel(Panel $panel): bool
    {
        return $this->is_staff && $this->hasVerifiedEmail();
    }

    /**
     * Language for emails and notifications: set at registration and by the language switcher.
     */
    public function preferredLocale(): string
    {
        return Locales::supportedOrNull($this->locale) ?? Locales::default();
    }

    /**
     * Whether this staff member has finished setting up two-factor authentication in the admin panel.
     */
    public function hasStaffMultiFactor(): bool
    {
        return filled($this->app_authentication_secret);
    }

    /**
     * @return BelongsToMany<Account, $this, AccountMembership>
     */
    public function accounts(): BelongsToMany
    {
        return $this->belongsToMany(Account::class)
            ->using(AccountMembership::class)
            ->withPivot('role')
            ->withTimestamps();
    }

    public function roleIn(Account $account): ?AccountRole
    {
        $membership = AccountMembership::query()
            ->where('account_id', $account->getKey())
            ->where('user_id', $this->getKey())
            ->first();

        return $membership?->role;
    }
}
