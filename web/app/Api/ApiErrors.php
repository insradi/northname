<?php

namespace App\Api;

use App\Enums\ApiErrorCode;
use App\Settings\MissingSettingException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

/**
 * Every refusal of the customer API in one shape (P74, Shapes: Error), whatever threw it. What went wrong inside stays in our
 * log, under the call's ID.
 */
final class ApiErrors
{
    /** The attribute of the request that carries the call's ID. */
    public const REQUEST_ID = 'api.request_id';

    public static function render(Throwable $error, Request $request): JsonResponse
    {
        $problem = match (true) {
            $error instanceof ApiProblem => $error,
            $error instanceof ValidationException => ApiProblem::invalid(self::fields($error)),
            $error instanceof AuthenticationException => new ApiProblem(ApiErrorCode::Unauthenticated),
            $error instanceof MissingSettingException => new ApiProblem(ApiErrorCode::Unavailable),
            $error instanceof HttpExceptionInterface => new ApiProblem(self::reason($error->getStatusCode()), headers: self::headers($error)),
            default => new ApiProblem(ApiErrorCode::ServerError),
        };

        return self::response($problem, $request);
    }

    public static function response(ApiProblem $problem, Request $request): JsonResponse
    {
        // A call that found no endpoint never got an ID on its way in.
        $id = $request->attributes->get(self::REQUEST_ID) ?? (string) Str::uuid7();

        return new JsonResponse(['error' => [
            'code' => $problem->reason->value,
            'message' => $problem->getMessage(),
            // An empty list and an empty object look alike in PHP; both are said as "nothing".
            'fields' => $problem->fields === [] ? null : $problem->fields,
            'details' => $problem->details === [] ? null : $problem->details,
            'request_id' => $id,
        ]], $problem->reason->status(), ['X-Request-Id' => $id] + $problem->headers, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    private static function reason(int $status): ApiErrorCode
    {
        return match (true) {
            $status === 401 => ApiErrorCode::Unauthenticated,
            $status === 403 => ApiErrorCode::RoleForbidden,
            $status === 404 => ApiErrorCode::NotFound,
            $status === 405 => ApiErrorCode::MethodNotAllowed,
            $status === 429 => ApiErrorCode::RateLimited,
            $status === 503 => ApiErrorCode::Unavailable,
            $status < 500 => ApiErrorCode::Refused,
            default => ApiErrorCode::ServerError,
        };
    }

    /**
     * What a client needs to go on: how long to wait, or which methods there are.
     *
     * @return array<string, string>
     */
    private static function headers(HttpExceptionInterface $error): array
    {
        $headers = [];

        foreach ($error->getHeaders() as $name => $value) {
            if (is_scalar($value) && in_array(strtolower((string) $name), ['retry-after', 'allow'], true)) {
                $headers[(string) $name] = (string) $value;
            }
        }

        return $headers;
    }

    /**
     * @return array<string, list<string>>
     */
    private static function fields(ValidationException $error): array
    {
        $fields = [];

        foreach ($error->errors() as $field => $messages) {
            $fields[(string) $field] = array_values(array_map(strval(...), (array) $messages));
        }

        return $fields;
    }
}
