<?php

namespace App\Listeners;

use App\Models\User;
use App\Notifications\NewSignIn;
use App\Privacy\IpAddress;
use App\Providers\FortifyServiceProvider;
use App\Security\SecurityAlerts;
use App\Support\Audit;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\PasswordReset;
use Illuminate\Auth\Events\Verified;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Laravel\Fortify\Events\RecoveryCodeReplaced;
use Laravel\Fortify\Events\RecoveryCodesGenerated;
use Laravel\Fortify\Events\TwoFactorAuthenticationConfirmed;
use Laravel\Fortify\Events\TwoFactorAuthenticationDisabled;
use Laravel\Fortify\Events\TwoFactorAuthenticationEnabled;

/**
 * Writes security events to the audit log (discovered automatically: one handle* method per event).
 */
class RecordSecurityEvents
{
    public function handleLogin(Login $event): void
    {
        $user = $event->user;

        if (! $user instanceof User) {
            return;
        }

        $ip = request()->ip();
        $previousIp = $user->last_login_ip;

        $user->forceFill(['last_login_at' => now(), 'last_login_ip' => $ip])->saveQuietly();

        Audit::record('auth.login', $user, ['guard' => $event->guard, 'remember' => $event->remember]);

        if ($previousIp !== null && $previousIp !== $ip) {
            $user->notify(new NewSignIn((string) $ip, (string) request()->userAgent()));
        }
    }

    public function handleFailed(Failed $event): void
    {
        Audit::record('auth.failed', $event->user instanceof User ? $event->user : null, [
            'guard' => $event->guard,
            'email' => self::address($event->credentials['email'] ?? null),
        ]);
    }

    /**
     * What somebody typed as their address, if it is one: people type their password into the wrong box, and that must not end up in a
     * log (P51).
     */
    private static function address(mixed $typed): string
    {
        $typed = is_string($typed) ? Str::lower(trim($typed)) : '';

        return filter_var($typed, FILTER_VALIDATE_EMAIL) === false ? '(not an email address)' : $typed;
    }

    public function handleLockout(Lockout $event): void
    {
        Audit::record('auth.lockout', null, [
            'email' => self::address($event->request->input('email')),
        ]);
    }

    public function handlePasswordReset(PasswordReset $event): void
    {
        $user = $event->user instanceof User ? $event->user : null;
        Audit::record('auth.password_reset', $user);

        if ($user !== null) {
            $ip = request()->ip();
            Cache::put(FortifyServiceProvider::newPasswordAt($user, IpAddress::subscriber((string) $ip)), true, now()->addDay());
            app(SecurityAlerts::class)->passwordChanged($user, $ip);
        }
    }

    public function handleVerified(Verified $event): void
    {
        Audit::record('user.email_verified', $event->user instanceof User ? $event->user : null);
    }

    public function handleTwoFactorEnabled(TwoFactorAuthenticationEnabled $event): void
    {
        $this->twoFactor('two_factor.enabled', $event->user);
    }

    public function handleTwoFactorConfirmed(TwoFactorAuthenticationConfirmed $event): void
    {
        $this->twoFactor('two_factor.confirmed', $event->user);
    }

    public function handleTwoFactorDisabled(TwoFactorAuthenticationDisabled $event): void
    {
        $this->twoFactor('two_factor.disabled', $event->user);
    }

    public function handleRecoveryCodesGenerated(RecoveryCodesGenerated $event): void
    {
        $this->twoFactor('two_factor.recovery_codes_generated', $event->user);
    }

    public function handleRecoveryCodeReplaced(RecoveryCodeReplaced $event): void
    {
        $this->twoFactor('two_factor.recovery_code_used', $event->user);
    }

    private function twoFactor(string $event, mixed $user): void
    {
        Audit::record($event, $user instanceof User ? $user : null);
    }
}
