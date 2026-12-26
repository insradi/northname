<?php

namespace App\Security;

use App\Models\AccountRecovery;
use App\Models\DelayedChange;
use App\Models\TransferAwayRequest;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\URL;

/**
 * The links in security emails (P49). Each is signed for one person and one purpose, so it works without signing in,
 * and it stops working when what it acts on is over: a transfer away goes through after five days, a delayed change
 * at its time, a recovery when its waiting period ends.
 */
final class SecurityLinks
{
    public static function transferAway(TransferAwayRequest $request, User $user): string
    {
        $detected = $request->getAttribute('detected_at');
        $from = $detected instanceof CarbonInterface ? $detected : now();

        return URL::temporarySignedRoute(
            'security.transfer-away',
            $from->copy()->addDays(config()->integer('northname.security.deny_link_days')),
            ['transferAwayRequest' => $request->uuid, 'user' => $user->id],
        );
    }

    /**
     * @param  'confirm'|'cancel'  $action
     */
    public static function delayedChange(DelayedChange $change, string $action, User $user): string
    {
        return URL::temporarySignedRoute(
            'security.delayed-change',
            self::until($change->getAttribute('effective_at')),
            ['delayedChange' => $change->uuid, 'action' => $action, 'user' => $user->id],
        );
    }

    public static function recovery(AccountRecovery $recovery, User $user): string
    {
        return URL::temporarySignedRoute(
            'security.recovery',
            self::until($recovery->getAttribute('completes_at')),
            ['accountRecovery' => $recovery->uuid, 'user' => $user->id],
        );
    }

    private static function until(mixed $moment): CarbonInterface
    {
        return $moment instanceof CarbonInterface ? $moment : now()->addDay();
    }
}
