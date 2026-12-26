<?php

namespace App\Http\Middleware\Api;

use App\Api\ApiCall;
use App\Api\ApiProblem;
use App\Api\Spec\InputCheck;
use App\Api\Spec\Shape;
use App\Enums\ApiErrorCode;
use App\Enums\ApiScope;
use Closure;
use Illuminate\Http\Request;
use stdClass;
use Symfony\Component\HttpFoundation\Response;

/**
 * Holds a call to the customer API (P74) to its endpoint's description: the scope it needs, the parameters it takes, and the
 * body it wants. What passes is in ApiCall for the controller.
 */
class CheckApiCall
{
    public function handle(Request $request, Closure $next): Response
    {
        $call = ApiCall::current($request) ?? throw new ApiProblem(ApiErrorCode::Unauthenticated);
        $endpoint = $call->endpoint;
        $scopes = array_map(fn (ApiScope $scope): string => $scope->value, $endpoint->scopes);

        if ($scopes !== [] && array_intersect($scopes, $call->token->abilities) === []) {
            throw new ApiProblem(ApiErrorCode::MissingScope, 'This token doesn’t have the scope '.implode(' or ', $scopes).'.', details: ['scopes' => $scopes]);
        }

        $query = InputCheck::typed($endpoint->query, $request->query->all());
        $sent = json_encode((object) $query);

        if ($sent === false) {
            throw new ApiProblem(ApiErrorCode::ValidationFailed, 'The parameters aren’t valid UTF-8.');
        }

        $problems = InputCheck::problems(Shape::input($endpoint->query, $endpoint->needs), json_decode($sent));

        if ($problems !== []) {
            throw ApiProblem::invalid($problems);
        }

        $call->query = $query;

        if ($endpoint->body !== null) {
            $call->input = $this->body($request, $endpoint->body);
        }

        return $next($request);
    }

    /**
     * @param  array<string, mixed>  $schema
     * @return array<string, mixed>
     */
    private function body(Request $request, array $schema): array
    {
        $sent = trim($request->getContent());
        $body = $sent === '' ? new stdClass : json_decode($sent, false, 32);

        if (! $body instanceof stdClass) {
            throw new ApiProblem(ApiErrorCode::InvalidJson);
        }

        $problems = InputCheck::problems($schema, $body);

        if ($problems !== []) {
            throw ApiProblem::invalid($problems);
        }

        $input = [];

        foreach ((array) json_decode((string) json_encode($body), true) as $field => $value) {
            $input[(string) $field] = $value;
        }

        return $input;
    }
}
