<?php

namespace App\Api\Spec;

use App\Enums\ApiErrorCode;
use App\Enums\ApiScope;
use App\Enums\WebhookEventType;
use App\Http\Middleware\Api\LimitApiCalls;
use App\Support\Brand;
use stdClass;

/**
 * The customer API described in OpenAPI 3.1 (P74), made from the endpoints themselves: `/api/v1/openapi.json`, from which people
 * generate clients. CI holds it to the specification's own schema.
 */
final class OpenApi
{
    public const VERSION = '1.0.0';

    /**
     * @return array<string, mixed>
     */
    public static function document(): array
    {
        $tags = [];

        foreach (Endpoints::GROUPS as $group => $name) {
            $tags[] = ['name' => $name, 'externalDocs' => ['url' => route('developers.section', ['locale' => 'en', 'section' => $group])]];
        }

        return [
            'openapi' => '3.1.0',
            'info' => [
                'title' => Brand::name().' API',
                'version' => self::VERSION,
                'description' => 'Domains, DNS, orders and invoices of an account, for the account’s own programs. New fields, codes and events may be added without a new version, so ignore what you don’t know.',
                'termsOfService' => route('legal.terms', ['locale' => 'en']),
                'contact' => ['url' => route('support.create', ['locale' => 'en'])],
            ],
            'externalDocs' => ['url' => route('developers', ['locale' => 'en'])],
            'servers' => [['url' => url('/api/v1')]],
            'security' => [['token' => []]],
            'tags' => $tags,
            'paths' => self::paths(),
            'webhooks' => self::webhooks(),
            'components' => [
                'schemas' => Shapes::all(),
                'securitySchemes' => ['token' => [
                    'type' => 'http',
                    'scheme' => 'bearer',
                    'description' => 'A token made in the client area. Scopes: '.implode('; ', array_map(fn (ApiScope $scope): string => "`{$scope->value}`: ".$scope->label(), ApiScope::cases())).'.',
                ]],
                'parameters' => ['IdempotencyKey' => self::idempotencyKey(false), 'NeededIdempotencyKey' => self::idempotencyKey(true)],
                'headers' => self::headers(),
            ],
        ];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private static function paths(): array
    {
        $paths = [];

        foreach (Endpoints::all() as $endpoint) {
            $paths[$endpoint->uri][strtolower($endpoint->method)] = self::operation($endpoint);
        }

        return $paths;
    }

    /**
     * @return array<string, mixed>
     */
    private static function operation(Endpoint $endpoint): array
    {
        $parameters = [];

        foreach ($endpoint->path as $name => $schema) {
            $parameters[] = self::parameter($name, 'path', $schema, true);
        }

        foreach ($endpoint->query as $name => $schema) {
            $parameters[] = self::parameter($name, 'query', $schema, in_array($name, $endpoint->needs, true));
        }

        if ($endpoint->isWrite()) {
            $parameters[] = ['$ref' => '#/components/parameters/'.($endpoint->buys ? 'NeededIdempotencyKey' : 'IdempotencyKey')];
        }

        return array_filter([
            'operationId' => $endpoint->id,
            'tags' => [Endpoints::GROUPS[$endpoint->group]],
            'summary' => $endpoint->summary,
            'description' => $endpoint->about,
            'security' => $endpoint->scopes === [] ? [['token' => []]] : array_map(fn (ApiScope $scope): array => ['token' => [$scope->value]], $endpoint->scopes),
            'parameters' => $parameters,
            'requestBody' => $endpoint->body === null ? null : [
                'required' => ($endpoint->body['required'] ?? []) !== [],
                'content' => ['application/json' => array_filter(['schema' => $endpoint->body, 'example' => $endpoint->sample])],
            ],
            'responses' => self::responses($endpoint),
        ], fn (mixed $part): bool => $part !== null && $part !== '' && $part !== []);
    }

    /**
     * @return array<array-key, mixed>
     */
    private static function responses(Endpoint $endpoint): array
    {
        $responses = [];
        $headers = array_map(fn (string $name): array => ['$ref' => "#/components/headers/{$name}"], array_combine(array_keys(self::headers()), array_keys(self::headers())));

        foreach (array_keys($endpoint->answers) as $status) {
            $answer = $endpoint->answer($status);
            $responses[(string) $status] = [
                'description' => match (true) {
                    $endpoint->pdf => 'The PDF.',
                    $status === 201 => 'Made.',
                    $status === 202 => 'Accepted; it isn’t done yet.',
                    count($endpoint->answers) > 1 => 'It is like that already.',
                    default => 'Here it is.',
                },
                'headers' => $headers,
                'content' => $answer === null ? ['application/pdf' => new stdClass] : ['application/json' => ['schema' => $answer]],
            ];
        }

        $codes = [];

        foreach ($endpoint->refusals() as $code) {
            $codes[$code->status()][] = $code;
        }

        ksort($codes);

        foreach ($codes as $status => $reasons) {
            $responses[(string) $status] = [
                'description' => implode("\n\n", array_map(fn (ApiErrorCode $code): string => "`{$code->value}`: {$code->meaning()}", $reasons)),
                'content' => ['application/json' => ['schema' => Shape::named('Error')]],
            ];
        }

        return $responses;
    }

    /**
     * What we send to customers' own addresses.
     *
     * @return array<string, mixed>
     */
    private static function webhooks(): array
    {
        $webhooks = [];

        foreach (WebhookEventType::cases() as $type) {
            $webhooks[$type->value] = ['post' => [
                'operationId' => 'on'.str_replace(' ', '', ucwords(str_replace(['.', '_'], ' ', $type->value))),
                'summary' => $type->value,
                'description' => $type->about(),
                'security' => [new stdClass],
                'parameters' => [
                    self::parameter('webhook-id', 'header', Shape::text('The event, the same at every try.', '0199a7c4-2f5e-7c31-9b1d-5d1f6d2c8a10'), true),
                    self::parameter('webhook-timestamp', 'header', Shape::text('When this try was sent, in seconds since 1970.', '1801387800'), true),
                    self::parameter('webhook-signature', 'header', Shape::text('`v1,` and the signature, in base64: an HMAC with SHA-256 of `webhook-id`, `webhook-timestamp` and the body, joined with full stops. More than one, with spaces between, while a new secret takes over.', 'v1,K5oZfzN95Z9UVu1EsfQmfVNQhnkZ2pj9o9NDN/H/pI4='), true),
                ],
                'requestBody' => ['required' => true, 'content' => ['application/json' => ['schema' => Shapes::delivery($type)]]],
                'responses' => ['2XX' => ['description' => 'Got it. Anything else, and we try again for a day.']],
            ]];
        }

        return $webhooks;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private static function headers(): array
    {
        return [
            'X-Request-Id' => ['description' => 'The call, for when you ask us about it.', 'schema' => ['type' => 'string']],
            'RateLimit-Limit' => ['description' => 'How many calls you may make in the current minute. Of several limits, the one that runs out first.', 'schema' => ['type' => 'integer', 'examples' => [config()->integer('northname.api.calls_per_token')]]],
            'RateLimit-Remaining' => ['description' => 'How many of them are left.', 'schema' => ['type' => 'integer', 'examples' => [config()->integer('northname.api.calls_per_token') - 1]]],
            'RateLimit-Reset' => ['description' => 'In how many seconds you get all of them back.', 'schema' => ['type' => 'integer', 'examples' => [60]]],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function idempotencyKey(bool $needed): array
    {
        return self::parameter('Idempotency-Key', 'header', Shape::text('A new value for each thing you do, such as a UUID. Send the call again with the same one when you got no answer: it is done once, and you get the first answer again, for '.config()->integer('northname.api.idempotency_hours').' hours.', '6f1e2d3c-4b5a-4968-8776-655443322110', 1, 255), $needed);
    }

    /**
     * @param  array<string, mixed>  $schema
     * @return array<string, mixed>
     */
    private static function parameter(string $name, string $in, array $schema, bool $needed): array
    {
        $about = $schema['description'] ?? '';
        unset($schema['description']);

        return ['name' => $name, 'in' => $in, 'description' => $about, 'required' => $needed, 'schema' => $schema];
    }

    /**
     * The narrower limits, as the documentation tells them.
     *
     * @return array<string, int> Budget => calls a minute
     */
    public static function budgets(): array
    {
        $budgets = [];

        foreach (Endpoints::all() as $endpoint) {
            if ($endpoint->budget !== null) {
                $budgets[$endpoint->budget] = LimitApiCalls::budget($endpoint->budget);
            }
        }

        return $budgets;
    }
}
