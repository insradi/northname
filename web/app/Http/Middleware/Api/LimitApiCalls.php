<?php

namespace App\Http\Middleware\Api;

use App\Api\ApiCall;
use App\Api\ApiProblem;
use App\Enums\ApiErrorCode;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

/**
 * How much of the customer API one token, one account and one kind of call may use in a minute (P74). Every answer says how much
 * is left of the one that runs out first.
 */
class LimitApiCalls
{
    private const SECONDS = 60;

    /** An order that never came to its end gives up its turn after this. */
    private const TURN_SECONDS = 150;

    public function handle(Request $request, Closure $next): Response
    {
        $call = ApiCall::current($request) ?? throw new ApiProblem(ApiErrorCode::Unauthenticated);
        $limits = [
            "api:token:{$call->token->id}" => config()->integer('northname.api.calls_per_token'),
            "api:account:{$call->account->id}" => config()->integer('northname.api.calls_per_account'),
        ];

        if ($call->endpoint->budget !== null) {
            $limits["api:{$call->endpoint->budget}:{$call->account->id}"] = self::budget($call->endpoint->budget);
        }

        foreach ($limits as $key => $limit) {
            if (RateLimiter::tooManyAttempts($key, $limit)) {
                $wait = max(1, RateLimiter::availableIn($key));

                throw new ApiProblem(ApiErrorCode::RateLimited, headers: ['Retry-After' => (string) $wait] + self::headers($limit, 0, $wait));
            }
        }

        // An order asks the registries about each of its names, which takes a while: an account places one at a time.
        $turn = $call->endpoint->buys ? Cache::lock("api:ordering:{$call->account->id}", self::TURN_SECONDS) : null;

        if ($turn?->get() === false) {
            throw new ApiProblem(ApiErrorCode::RateLimited, 'Another order of this account is being placed. Send this one when that one has its answer.', headers: ['Retry-After' => '5']);
        }

        try {
            $tightest = null;

            foreach ($limits as $key => $limit) {
                $left = max(0, $limit - RateLimiter::hit($key, self::SECONDS));

                if ($tightest === null || $left < $tightest[1]) {
                    $tightest = [$limit, $left, max(1, RateLimiter::availableIn($key))];
                }
            }

            $response = $next($request);
        } finally {
            $turn?->release();
        }

        foreach (self::headers(...$tightest) as $name => $value) {
            $response->headers->set($name, $value);
        }

        return $response;
    }

    /**
     * Checking names costs the registries the same as a search in the shop, so it has that search's budget.
     */
    public static function budget(string $name): int
    {
        return $name === 'availability'
            ? config()->integer('northname.storefront.searches_per_minute')
            : config()->integer("northname.api.budgets.{$name}");
    }

    /**
     * @return array<string, string>
     */
    private static function headers(int $limit, int $left, int $seconds): array
    {
        return ['RateLimit-Limit' => (string) $limit, 'RateLimit-Remaining' => (string) $left, 'RateLimit-Reset' => (string) $seconds];
    }
}
