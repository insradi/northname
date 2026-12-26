<?php

namespace App\Http\Middleware\Api;

use App\Api\ApiCall;
use App\Api\ApiProblem;
use App\Api\Spec\Endpoints;
use App\Api\Tokens\TokenUse;
use App\Enums\ApiErrorCode;
use App\Models\User;
use App\Privacy\IpAddress;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

/**
 * Who is calling the customer API (P74): a token that is still good, from an address it may be used from, whose owner is still
 * in the account. Everything after this works in that account and with that member's role.
 */
class AuthenticateApiToken
{
    public function __construct(private readonly TokenUse $use) {}

    public function handle(Request $request, Closure $next): Response
    {
        $ip = (string) $request->ip();
        $wrong = 'api:wrong-tokens:'.IpAddress::subscriber($ip);

        if (RateLimiter::tooManyAttempts($wrong, config()->integer('northname.api.wrong_tokens_per_minute'))) {
            throw new ApiProblem(ApiErrorCode::RateLimited, 'Too many calls with a wrong token. Check it before you try again.', headers: ['Retry-After' => (string) RateLimiter::availableIn($wrong)]);
        }

        $call = $this->call($request);

        if ($call === null) {
            RateLimiter::hit($wrong);

            throw new ApiProblem(ApiErrorCode::Unauthenticated, headers: ['WWW-Authenticate' => 'Bearer']);
        }

        if (! TokenUse::isAllowed($call->token, $ip)) {
            throw new ApiProblem(ApiErrorCode::AddressNotAllowed, "This token doesn’t work from {$ip}.");
        }

        Auth::shouldUse('sanctum');
        $this->use->note($call->token, $call->user, $call->account, $ip);
        $request->attributes->set(ApiCall::class, $call);

        return $next($request);
    }

    /**
     * Null unless the token is good and its owner still in the account.
     */
    private function call(Request $request): ?ApiCall
    {
        $user = Auth::guard('sanctum')->user();

        if (! $user instanceof User || $user->is_staff || $user->isClosed()) {
            return null;
        }

        $token = $user->currentAccessToken();
        $account = $token->account()->first();

        if ($account === null || $account->closed_at !== null) {
            return null;
        }

        $role = $user->roleIn($account);

        return $role === null ? null : new ApiCall(Endpoints::of($request->route()?->getName()), $token, $user, $account, $role);
    }
}
