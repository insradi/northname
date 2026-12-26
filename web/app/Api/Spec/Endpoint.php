<?php

namespace App\Api\Spec;

use App\Enums\ApiErrorCode;
use App\Enums\ApiScope;

/**
 * One call of the customer API (P74): where it is, what it takes and gives, and which scope it needs. The route, the check of
 * what is sent, the OpenAPI description and the documentation page are all made from it.
 */
final readonly class Endpoint
{
    /**
     * @param  array{0: class-string, 1: string}  $action  Controller and method
     * @param  string  $id  Its name in the description (operationId), in the routes and in the tests
     * @param  list<ApiScope>  $scopes  Any one of these will do; none means that every token may
     * @param  array<int, string|null>  $answers  Status => the shape it answers with (Shapes), "Name[]" for a page of them, null for none
     * @param  list<ApiErrorCode>  $refuses  Its own reasons to refuse, besides those every call can have
     * @param  array<string, array<string, mixed>>  $path  What the parts of the address in braces are
     * @param  array<string, array<string, mixed>>  $query
     * @param  array<string, mixed>|null  $body
     * @param  bool  $buys  It spends money, so it wants an Idempotency-Key
     * @param  string|null  $budget  The narrower limit it has besides the general ones (LimitApiCalls)
     * @param  array<string, mixed>|null  $sample  A body for the documentation's examples
     * @param  list<string>  $needs  Query parameters that can't be left out
     */
    public function __construct(
        public string $method,
        public string $uri,
        public array $action,
        public string $id,
        public string $group,
        public string $summary,
        public string $about,
        public array $scopes,
        public array $answers,
        public array $refuses = [],
        public array $path = [],
        public array $query = [],
        public ?array $body = null,
        public bool $buys = false,
        public ?string $budget = null,
        public bool $pdf = false,
        public ?array $sample = null,
        public array $needs = [],
    ) {}

    public function isWrite(): bool
    {
        return $this->method !== 'GET';
    }

    /**
     * Whether it answers with a page of a list, whose next one is asked for with a cursor.
     */
    public function isPaged(): bool
    {
        return isset($this->query['cursor']);
    }

    /**
     * The whole body it answers with, for a status.
     *
     * @return array<string, mixed>|null Null when it isn't JSON
     */
    public function answer(int $status): ?array
    {
        $shape = $this->answers[$status];

        if ($shape === null) {
            return null;
        }

        $data = str_ends_with($shape, '[]') ? Shape::many('', Shape::named(substr($shape, 0, -2))) : Shape::named($shape);

        return Shape::thing('', ['data' => $data] + ($this->isPaged() ? [
            'next_cursor' => Shape::orNull(Shape::text('Send it as `cursor` to get the next page. Null on the last one.', 'eyJpZCI6MTIwNCwiX3BvaW50c1RvTmV4dEl0ZW1zIjp0cnVlfQ')),
        ] : []));
    }

    /**
     * Everything it can refuse with: its own reasons, then those that come with what it is.
     *
     * @return list<ApiErrorCode>
     */
    public function refusals(): array
    {
        $refusals = [...$this->refuses];

        if ($this->path !== []) {
            $refusals[] = ApiErrorCode::NotFound;
        }

        if ($this->isWrite()) {
            $refusals[] = ApiErrorCode::RoleForbidden;
            $refusals[] = ApiErrorCode::IdempotencyKeyReused;
            $refusals[] = ApiErrorCode::IdempotencyInProgress;
            $refusals[] = ApiErrorCode::IdempotencyUnfinished;
        }

        if ($this->buys) {
            $refusals[] = ApiErrorCode::IdempotencyKeyRequired;
        }

        if ($this->body !== null) {
            $refusals[] = ApiErrorCode::InvalidJson;
        }

        if ($this->body !== null || $this->query !== []) {
            $refusals[] = ApiErrorCode::ValidationFailed;
        }

        if ($this->scopes !== []) {
            $refusals[] = ApiErrorCode::MissingScope;
        }

        $refusals = [...$refusals, ApiErrorCode::Unauthenticated, ApiErrorCode::AddressNotAllowed, ApiErrorCode::RateLimited, ApiErrorCode::Unavailable, ApiErrorCode::ServerError];

        return array_values(array_unique($refusals, SORT_REGULAR));
    }
}
