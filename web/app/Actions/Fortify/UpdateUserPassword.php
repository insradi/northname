<?php

namespace App\Actions\Fortify;

use App\Models\User;
use App\Security\SecurityAlerts;
use App\Support\Audit;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\UpdatesUserPasswords;

class UpdateUserPassword implements UpdatesUserPasswords
{
    use PasswordValidationRules;

    public function __construct(private readonly SecurityAlerts $alerts) {}

    /**
     * Validate and update the user's password. Everybody signed in with the old one is signed out (AuthenticateSession, P51).
     *
     * @param  array<string, string>  $input
     *
     * @throws ValidationException
     */
    public function update(User $user, array $input): void
    {
        Validator::make($input, [
            'current_password' => ['required', 'string', 'current_password:web'],
            'password' => $this->passwordRules(),
        ], [
            'current_password.current_password' => __('The provided password does not match your current password.'),
        ])->validateWithBag('updatePassword');

        $user->forceFill([
            'password' => Hash::make($input['password']),
        ])->save();

        Audit::record('user.password_changed', $user);
        $this->alerts->passwordChanged($user, request()->ip());
    }
}
