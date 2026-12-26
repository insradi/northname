<?php

namespace App\Api;

use Closure;
use Illuminate\Contracts\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Pagination\Cursor;
use UnexpectedValueException;

/**
 * What the API answers (P74): one thing under `data`, or a page of them with the cursor of the next.
 */
final class Reply
{
    /**
     * @param  array<array-key, mixed>  $data
     */
    public static function with(array $data, int $status = 200): JsonResponse
    {
        return self::json(['data' => $data], $status);
    }

    /**
     * A page of a list, in an order that ends in something unique: rows that come or go meanwhile neither repeat nor hide others.
     *
     * @template TModel of Model
     *
     * @param  Builder  $query
     * @param  Closure(TModel): array<string, mixed>  $shape
     */
    public static function page(ApiCall $call, $query, Closure $shape): JsonResponse
    {
        $typed = $call->query['cursor'] ?? null;
        $cursor = is_string($typed) ? Cursor::fromEncoded($typed) : null;
        $limit = $call->query['limit'] ?? null;

        // Anybody can write a cursor of their own, so what is in it must at least be plain values.
        if ($typed !== null && ($cursor === null || ! array_all($cursor->toArray(), fn (mixed $value): bool => is_scalar($value)))) {
            throw self::badCursor();
        }

        try {
            $page = $query->cursorPaginate(is_int($limit) ? $limit : config()->integer('northname.api.page_size'), ['*'], 'cursor', $cursor);
        } catch (UnexpectedValueException) {
            throw self::badCursor();
        }

        /** @var list<TModel> $rows */
        $rows = $page->items();

        return self::json(['data' => array_map($shape, $rows), 'next_cursor' => $page->nextCursor()?->encode()]);
    }

    /**
     * @param  array<string, mixed>  $body
     */
    private static function json(array $body, int $status = 200): JsonResponse
    {
        return new JsonResponse($body, $status, [], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    private static function badCursor(): ApiProblem
    {
        return ApiProblem::invalid(['cursor' => ['This isn’t a cursor of this list. Leave it out to start from the beginning.']]);
    }
}
