<?php

namespace App\Actions\Fortify;

use App\Enums\AccountRole;
use App\Invitations\Invitations;
use App\Models\Account;
use App\Models\User;
use App\Support\Audit;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Laravel\Fortify\Contracts\CreatesNewUsers;

class CreateNewUser implements CreatesNewUsers
{
    use PasswordValidationRules;

    /**
     * Validate and create a newly registered customer, with a personal account they own.
     *
     * @param  array<string, string>  $input
     *
     * @throws ValidationException
     */
    public function create(array $input): User
    {
        Validator::make($input, [
            'name' => ['required', 'string', 'max:255'],
            'email' => [
                'required',
                'string',
                'email',
                'max:255',
                Rule::unique(User::class),
            ],
            'password' => $this->passwordRules(),
        ])->validate();

        return DB::transaction(function () use ($input): User {
            $user = User::create([
                'name' => $input['name'],
                'email' => Str::lower($input['email']),
                'password' => Hash::make($input['password']),
                'locale' => app()->getLocale(),
            ]);

            $account = Account::create(['name' => $input['name']]);
            $account->users()->attach($user, ['role' => AccountRole::Owner->value]);

            Audit::record('user.registered', $user, accountId: $account->id);
            // Through somebody's link (P71)?
            app(Invitations::class)->accept($account, session()->pull(Invitations::SESSION_KEY));

            return $user;
        });
    }
}
