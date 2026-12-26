<?php

namespace App\ClientArea;

use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;

/**
 * The customer types their password again, and their authenticator code when they use one, before something that
 * can't be taken back or that hands over their data: showing a transfer code (P40), downloading their data or
 * closing their account (P57), giving domains away (P66), making an API token (P74).
 */
class IdentityCheck
{
    /** Wrong answers in a minute, counted together for every page that asks: somebody may be guessing in a session they took over. */
    private const int WRONG_PER_MINUTE = 5;

    public function __construct(private readonly TwoFactorAuthenticationProvider $twoFactor) {}

    /**
     * @throws ClientAreaProblem
     */
    public function verify(User $user, string $password, ?string $code): void
    {
        $wrong = 'identity-check:'.$user->id;

        if (RateLimiter::tooManyAttempts($wrong, self::WRONG_PER_MINUTE)) {
            throw new ClientAreaProblem(__('Too many wrong tries. Wait a minute, then try again.'));
        }

        if (! Hash::check($password, (string) $user->password)) {
            RateLimiter::hit($wrong);

            throw new ClientAreaProblem(__('That password is not right.'));
        }

        if ($user->hasEnabledTwoFactorAuthentication()) {
            $secret = decrypt((string) $user->two_factor_secret);

            if (! is_string($secret) || ! is_string($code) || ! $this->twoFactor->verify($secret, $code)) {
                RateLimiter::hit($wrong);

                throw new ClientAreaProblem(__('That authenticator code is not right.'));
            }
        }
    }
}
