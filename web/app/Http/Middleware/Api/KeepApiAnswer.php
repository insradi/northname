<?php

namespace App\Http\Middleware\Api;

use App\Api\ApiCall;
use App\Api\ApiProblem;
use App\Enums\ApiErrorCode;
use App\Models\ApiIdempotencyKey;
use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * A write to the customer API that is sent again does nothing twice (P74): with the same `Idempotency-Key` it gets the first
 * call's answer, for a day. Orders must have one, everything else may.
 *
 * A refusal isn't kept, because nothing was done: the same key can be tried again. A call that broke off is never run a second
 * time, because nobody can say how far it came.
 */
class KeepApiAnswer
{
    /** Longer than any call can take: nginx waits two minutes for its answer (infra/scripts/04-app-stack.sh). */
    private const RUNNING_SECONDS = 150;

    public function handle(Request $request, Closure $next): Response
    {
        $call = ApiCall::current($request) ?? throw new ApiProblem(ApiErrorCode::Unauthenticated);
        $key = (string) $request->header('Idempotency-Key');

        if (! $call->endpoint->isWrite() || ($key === '' && ! $call->endpoint->buys)) {
            return $next($request);
        }

        if ($key === '') {
            throw new ApiProblem(ApiErrorCode::IdempotencyKeyRequired);
        }

        if (preg_match('/^[\x21-\x7e]{1,255}$/', $key) !== 1) {
            throw ApiProblem::invalid(['Idempotency-Key' => ['It has to be 1 to 255 characters without spaces, such as a UUID.']]);
        }

        $fingerprint = hash_hmac('sha256', $request->method()."\n".$request->path()."\n".$request->getContent(), config()->string('app.key'));
        [$kept, $isFirst] = $this->claim($call->account->id, hash('sha256', $key), $fingerprint);

        if (! $isFirst) {
            return $this->again($kept, $fingerprint);
        }

        $response = $next($request);
        $status = $response->getStatusCode();

        if ($status < 300) {
            $kept->update(['status' => $status, 'answer' => (string) $response->getContent(), 'finished_at' => now()]);
        } elseif ($status !== 500) {
            $kept->delete();
        }

        return $response;
    }

    /**
     * @return array{0: ApiIdempotencyKey, 1: bool} The key's record, and whether this call is its first
     */
    private function claim(int $account, string $hash, string $fingerprint): array
    {
        // A key may be used for something else once its day is over.
        ApiIdempotencyKey::query()
            ->where('account_id', $account)
            ->where('key_hash', $hash)
            ->where('created_at', '<', now()->subHours(config()->integer('northname.api.idempotency_hours')))
            ->delete();

        try {
            return [ApiIdempotencyKey::create(['account_id' => $account, 'key_hash' => $hash, 'fingerprint' => $fingerprint]), true];
        } catch (UniqueConstraintViolationException) {
            return [ApiIdempotencyKey::query()->where('account_id', $account)->where('key_hash', $hash)->firstOrFail(), false];
        }
    }

    private function again(ApiIdempotencyKey $kept, string $fingerprint): JsonResponse
    {
        if (! hash_equals($kept->fingerprint, $fingerprint)) {
            throw new ApiProblem(ApiErrorCode::IdempotencyKeyReused);
        }

        if ($kept->status === null) {
            throw $kept->created_at?->lt(now()->subSeconds(self::RUNNING_SECONDS))
                ? new ApiProblem(ApiErrorCode::IdempotencyUnfinished)
                : new ApiProblem(ApiErrorCode::IdempotencyInProgress, headers: ['Retry-After' => '2']);
        }

        return new JsonResponse((string) $kept->answer, $kept->status, ['Idempotency-Replayed' => 'true'], json: true);
    }
}
