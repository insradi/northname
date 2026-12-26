<?php

namespace App\Actions\Fortify;

use App\ClientArea\ClientAreaProblem;
use App\ClientArea\IdentityCheck;
use App\Models\User;
use App\Security\SecurityAlerts;
use App\Support\Audit;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\UpdatesUserProfileInformation;

class UpdateUserProfileInformation implements UpdatesUserProfileInformation
{
    public function __construct(
        private readonly IdentityCheck $identity,
        private readonly SecurityAlerts $alerts,
    ) {}

    /**
     * Validate and update the given user's profile information.
     *
     * Links for a new password and for confirming changes go to the email address, so whoever has that has the account. A new one
     * therefore takes the password (and the authenticator code), and the old address hears of it (P51).
     *
     * @param  array<string, ?string>  $input
     *
     * @throws ValidationException
     */
    public function update(User $user, array $input): void
    {
        Validator::make($input, [
            'name' => ['required', 'string', 'max:255'],

            'email' => [
                'required',
                'string',
                'email',
                'max:255',
                Rule::unique('users')->ignore($user->id),
            ],
            'identity_password' => ['nullable', 'string'],
            'identity_code' => ['nullable', 'string', 'max:20'],
        ])->validateWithBag('updateProfileInformation');

        $email = Str::lower($input['email']);

        // Every user must verify their email address, so a new address needs verifying again.
        if ($email !== $user->email) {
            try {
                $this->identity->verify($user, $input['identity_password'] ?? '', $input['identity_code'] ?? null);
            } catch (ClientAreaProblem $problem) {
                throw ValidationException::withMessages(['identity_password' => $problem->getMessage()])->errorBag('updateProfileInformation');
            }

            $this->updateVerifiedUser($user, $input['name'], $email);

            return;
        }

        $user->forceFill(['name' => $input['name']])->save();
    }

    /**
     * Change the email address: it becomes unverified until the user opens the new verification link.
     */
    protected function updateVerifiedUser(User $user, string $name, string $email): void
    {
        $previousEmail = $user->email;

        $user->forceFill([
            'name' => $name,
            'email' => $email,
            'email_verified_at' => null,
        ])->save();

        Audit::record('user.email_changed', $user, ['from' => $previousEmail, 'to' => $email]);
        $this->alerts->emailChanged($user, $previousEmail);

        $user->sendEmailVerificationNotification();
    }
}
