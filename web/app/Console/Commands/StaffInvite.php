<?php

namespace App\Console\Commands;

use App\Enums\StaffRole;
use App\Models\User;
use App\Support\Audit;
use Filament\Facades\Filament;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;

class StaffInvite extends Command
{
    protected $signature = 'northname:staff-invite
        {email : Email address of the staff member}
        {--name= : Display name (defaults to the part of the email before @)}
        {--role= : owner, support, finance or read_only (new staff default to read_only; existing staff keep theirs)}';

    protected $description = 'Create or promote a staff user and print a one-time link to set the password';

    public function handle(): int
    {
        $email = Str::lower(trim((string) $this->argument('email')));

        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            $this->error("Not a valid email address: {$email}");

            return self::FAILURE;
        }

        $role = $this->option('role') === null ? null : StaffRole::tryFrom((string) $this->option('role'));

        if ($this->option('role') !== null && $role === null) {
            $this->error('The role must be one of: '.implode(', ', array_column(StaffRole::cases(), 'value')));

            return self::FAILURE;
        }

        $user = User::query()->firstOrNew(['email' => $email]);
        $created = ! $user->exists;

        if ($created) {
            $user->name = (string) ($this->option('name') ?: Str::before($email, '@'));
            // Random, never shown: the staff member sets their own password through the link below.
            $user->password = Str::password(64);
        }

        // Least privilege for someone new; an owner raises it in Admin → Security → Staff.
        $assigned = $role ?? ($user->is_staff ? $user->staff_role : null) ?? StaffRole::ReadOnly;
        $user->staff_role = $assigned;
        $user->is_staff = true;
        $user->email_verified_at ??= now();
        $user->save();

        $panel = Filament::getPanel('admin');
        Filament::setCurrentPanel($panel);

        $token = Password::broker($panel->getAuthPasswordBroker())->createToken($user);
        $url = $panel->getResetPasswordUrl($token, $user);

        Audit::record($created ? 'staff.created' : 'staff.promoted', $user, ['role' => $assigned->value]);

        $this->info(($created ? "Created staff user {$email}" : "{$email} is now staff").' with the role '.$assigned->getLabel().'.');
        $this->line('Open this one-time link to set the password (valid for '.(string) config('auth.passwords.users.expire').' minutes):');
        $this->line($url);
        $this->line('Then sign in at /admin and set up two-factor authentication.');

        return self::SUCCESS;
    }
}
