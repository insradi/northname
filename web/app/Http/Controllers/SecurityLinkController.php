<?php

namespace App\Http\Controllers;

use App\Enums\AccountRecoveryStatus;
use App\Enums\AccountRole;
use App\Enums\DelayedChangeStatus;
use App\Enums\TransferAwayStatus;
use App\Models\AccountRecovery;
use App\Models\DelayedChange;
use App\Models\TransferAwayRequest;
use App\Models\User;
use App\Security\AccountRecoveries;
use App\Security\ChangeDelay;
use App\Security\SecurityProblem;
use App\Security\TransfersAwayWatch;
use App\Support\Localization\Locales;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The links in security emails (P49). Each is signed for one person, so it works without signing in: the email is the
 * proof. Opening a link only shows what it would do; the button on the page does it, so a mail scanner that follows
 * links changes nothing. The page is in the recipient's language, like the email.
 */
class SecurityLinkController
{
    public function transferAway(Request $request, TransferAwayRequest $transferAwayRequest, User $user, TransfersAwayWatch $watch): Response
    {
        if (! $request->hasValidSignature()) {
            return $this->expired();
        }

        Locales::apply($user->preferredLocale());
        $domain = $transferAwayRequest->domain()->firstOrFail();
        $account = $domain->account()->firstOrFail();
        $problem = null;

        if ($request->isMethod('post')) {
            try {
                $watch->deny($transferAwayRequest, $user);
            } catch (SecurityProblem $exception) {
                $problem = $exception->getMessage();
            }

            $transferAwayRequest->refresh();
        }

        return response()->view('security.transfer-away', [
            'transfer' => $transferAwayRequest,
            'domain' => $domain,
            'allowed' => $user->roleIn($account)?->managesDomains() === true,
            'canDeny' => $transferAwayRequest->status === TransferAwayStatus::Pending,
            'problem' => $problem,
        ], $problem === null ? 200 : 422);
    }

    /**
     * @param  'confirm'|'cancel'  $action
     */
    public function delayedChange(Request $request, DelayedChange $delayedChange, string $action, User $user, ChangeDelay $delay): Response
    {
        if (! $request->hasValidSignature()) {
            return $this->expired();
        }

        Locales::apply($user->preferredLocale());
        $account = $delayedChange->account()->firstOrFail();
        $problem = null;

        if ($request->isMethod('post')) {
            try {
                if ($action === 'confirm') {
                    $delay->confirm($delayedChange, $user);
                } else {
                    $delay->cancel($delayedChange, $user);
                }
            } catch (SecurityProblem $exception) {
                $problem = $exception->getMessage();
            }

            $delayedChange->refresh();
        }

        $isOwner = $user->roleIn($account) === AccountRole::Owner;

        return response()->view('security.delayed-change', [
            'change' => $delayedChange,
            'account' => $account,
            'action' => $action,
            'confirmed' => $delayedChange->confirmations()->where('user_id', $user->id)->exists(),
            'allowed' => $action === 'confirm' ? $isOwner : $isOwner || (int) $delayedChange->getAttribute('requested_by') === $user->id,
            'waiting' => $delayedChange->status === DelayedChangeStatus::Waiting,
            'problem' => $problem,
        ], $problem === null ? 200 : 422);
    }

    public function recovery(Request $request, AccountRecovery $accountRecovery, User $user, AccountRecoveries $recoveries): Response
    {
        if (! $request->hasValidSignature()) {
            return $this->expired();
        }

        Locales::apply($user->preferredLocale());
        $problem = null;

        if ($request->isMethod('post')) {
            try {
                $recoveries->cancel($accountRecovery, $user, 'Cancelled from the link in the notice email.');
            } catch (SecurityProblem) {
                $problem = __('This request can no longer be cancelled here. Contact us.');
            }

            $accountRecovery->refresh();
        }

        return response()->view('security.recovery', [
            'recovery' => $accountRecovery,
            'customer' => $accountRecovery->user()->firstOrFail(),
            'waiting' => $accountRecovery->status === AccountRecoveryStatus::Waiting,
            'problem' => $problem,
        ], $problem === null ? 200 : 422);
    }

    /**
     * A link past its time, or one that was changed on the way.
     */
    private function expired(): Response
    {
        return response()->view('security.link-expired', [], 403);
    }
}
