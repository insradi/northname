<?php

namespace Tests\Support;

use App\Api\Spec\Endpoint;
use App\Api\Spec\InputCheck;
use App\Api\Spec\Shape;
use App\Api\Spec\Shapes;
use App\Enums\ApiErrorCode;
use Illuminate\Testing\TestResponse;
use Throwable;

/**
 * Holds every answer of the customer API to its description (P74): the status is one the endpoint has, a refusal is one it is
 * documented to give, and the body is what the shape says with nothing besides. Tests call the API through callApi(), so none of
 * them can get an undocumented answer without failing.
 */
final class ApiContract
{
    public static function check(TestResponse $response, Endpoint $endpoint): void
    {
        $status = $response->getStatusCode();
        $body = json_decode((string) $response->getContent());
        $error = $response->baseResponse->exception ?? null;

        // Something broke: what did says more than our answer, which tells nobody.
        if ($status === 500 && $error instanceof Throwable) {
            throw $error;
        }

        $about = "{$endpoint->id} answered {$status}: ".mb_substr((string) $response->getContent(), 0, 900);

        if ($status >= 400) {
            $code = ApiErrorCode::tryFrom((string) ($body->error->code ?? ''));

            expect($code)->not->toBeNull($about)
                ->and($code?->status())->toBe($status, $about)
                ->and($endpoint->refusals())->toContain($code)
                ->and(self::problems(Shape::named('Error'), $body))->toBe([], $about)
                // A program has no box to tick, no cart and no page to look at.
                ->and(preg_match('/\b(cart|tick|box|button|below|above|payment method|page|per line)\b/i', (string) $body->error->message))->toBe(0, $about);

            return;
        }

        expect(array_keys($endpoint->answers))->toContain($status);
        $shape = $endpoint->answer($status);

        if ($shape !== null) {
            expect(self::problems($shape, $body))->toBe([], $about);
        }
    }

    /**
     * @param  array<string, mixed>  $shape
     * @return array<string, list<string>>
     */
    public static function problems(array $shape, mixed $data): array
    {
        return InputCheck::problems(self::closed(Shapes::writtenOut($shape)), $data);
    }

    /**
     * @param  array<array-key, mixed>  $shape
     * @return array<array-key, mixed>
     */
    private static function closed(array $shape): array
    {
        if (isset($shape['properties']) && ! isset($shape['additionalProperties'])) {
            $shape['additionalProperties'] = false;
        }

        return array_map(fn (mixed $part): mixed => is_array($part) ? self::closed($part) : $part, $shape);
    }
}
