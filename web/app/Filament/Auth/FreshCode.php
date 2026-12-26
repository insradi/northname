<?php

namespace App\Filament\Auth;

use App\Models\User;
use Filament\Auth\MultiFactor\App\AppAuthentication;

/**
 * The code a staff member's authenticator app shows right now, asked for again before what can't be taken back: settings (P16)
 * and a notice to every customer (P56). A session somebody else got hold of isn't enough for those. Each code works once.
 */
final class FreshCode
{
    public static function accepts(mixed $code, User $user): bool
    {
        $secret = $user->getAppAuthenticationSecret();

        return ! blank($secret) && is_string($code) && $code !== ''
            && AppAuthentication::make()->verifyCode($code, $secret, shouldPreventCodeReuse: true);
    }
}
