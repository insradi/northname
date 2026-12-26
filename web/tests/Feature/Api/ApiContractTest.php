<?php

use App\Api\Resources\ChangeResource;
use App\Api\Spec\Endpoint;
use App\Api\Spec\Endpoints;
use App\Api\Spec\Examples;
use App\Api\Spec\InputCheck;
use App\Api\Spec\OpenApi;
use App\Api\Spec\Shape;
use App\Api\Spec\Shapes;
use App\Enums\ApiErrorCode;
use App\Enums\ApiScope;
use App\Enums\RegistryOperationType;
use App\Enums\WebhookEventType;
use App\Models\DnsZoneChange;
use App\Models\Invoice;
use App\Models\Order;
use App\Support\Localization\Locales;
use Illuminate\Routing\Route as RouteDefinition;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;
use Tests\Support\ApiContract;

/*
 * P74: the customer API is what its description says. Every endpoint is called once with success here, and callApi() holds each
 * answer to its shape; what each does is in the other tests of this folder.
 */

beforeEach(function () {
    Notification::fake();
});

it('has a route for every endpoint of the list, and no other', function () {
    $routes = collect(Route::getRoutes()->getRoutes())
        ->filter(fn (RouteDefinition $route): bool => str_starts_with($route->uri(), 'api/') && $route->getName() !== 'api.v1.description')
        ->map(fn (RouteDefinition $route): string => array_values(array_diff($route->methods(), ['HEAD']))[0].' /'.$route->uri())
        ->sort()->values()->all();
    $endpoints = collect(Endpoints::all());

    expect($routes)->toBe($endpoints->map(fn (Endpoint $endpoint): string => "{$endpoint->method} /api/v1{$endpoint->uri}")->sort()->values()->all())
        ->and($endpoints->pluck('id')->duplicates()->all())->toBe([])
        ->and($endpoints->pluck('group')->unique()->values()->all())->toBe(array_keys(Endpoints::GROUPS));

    foreach (Endpoints::all() as $endpoint) {
        preg_match_all('/\{(\w+)\}/', $endpoint->uri, $inBraces);
        expect(array_keys($endpoint->path))->toBe($inBraces[1], $endpoint->id)
            ->and($endpoint->answers)->not->toBe([])
            ->and($endpoint->summary)->not->toEndWith('.');
    }
});

it('describes itself in OpenAPI 3.1, to anybody who asks', function () {
    $response = $this->get('/api/v1/openapi.json')->assertOk()->assertHeader('Access-Control-Allow-Origin', '*');
    $document = $response->json();
    $operations = collect($document['paths'])->flatMap(fn (array $path): array => array_column($path, 'operationId'));

    expect($document['openapi'])->toBe('3.1.0')
        ->and($document['servers'][0]['url'])->toBe(url('/api/v1'))
        ->and($operations->sort()->values()->all())->toBe(collect(Endpoints::all())->pluck('id')->sort()->values()->all())
        ->and(array_keys($document['webhooks']))->toBe(array_column(WebhookEventType::cases(), 'value'));

    // Every reference leads somewhere. (The document as a whole is held to OpenAPI's own schema by scripts/quality/check.mjs.)
    preg_match_all('~"\$ref": "#/([^"]+)"~', (string) $response->getContent(), $references);
    expect($references[1])->not->toBe([]);

    foreach (array_unique($references[1]) as $reference) {
        expect(data_get($document, str_replace('/', '.', $reference)))->not->toBeNull($reference);
    }
});

it('says nothing of ours in another shop', function () {
    asAnotherShop();

    expect(tracesOfNorthname((string) $this->get('/api/v1/openapi.json')->getContent()))->toBe([]);
});

it('gives examples that are true', function () {
    foreach (Endpoints::all() as $endpoint) {
        expect(($endpoint->body === null) === ($endpoint->sample === null))->toBeTrue("{$endpoint->id} has a body without an example, or the other way round");

        if ($endpoint->body !== null) {
            expect(InputCheck::problems($endpoint->body, json_decode((string) json_encode($endpoint->sample))))->toBe([], $endpoint->id);
        }

        foreach (array_keys(array_filter($endpoint->answers)) as $status) {
            $answer = $endpoint->answer($status);
            expect(ApiContract::problems($answer, json_decode(Examples::json($answer))))->toBe([], "{$endpoint->id} {$status}");
        }
    }

    foreach (WebhookEventType::cases() as $type) {
        $delivery = Shapes::delivery($type);
        expect(ApiContract::problems($delivery, json_decode(Examples::json($delivery))))->toBe([], $type->value);
    }
});

it('explains every code, and uses every code', function () {
    $used = collect(Endpoints::all())->flatMap(fn (Endpoint $endpoint): array => $endpoint->refusals())->unique();
    // Where there is no endpoint to describe them.
    $general = [ApiErrorCode::MethodNotAllowed];

    foreach (ApiErrorCode::cases() as $code) {
        expect($code->meaning())->toEndWith('.')
            ->and($code->status())->toBeGreaterThanOrEqual(400)
            ->and($used->contains($code) || in_array($code, $general, true))->toBeTrue("{$code->value} belongs to no endpoint");
    }
});

/**
 * One successful call to every endpoint, by its name.
 *
 * @return array<string, Closure>
 */
function apiTour(): array
{
    $order = fn (array $body): array => $body + ['accept' => ['our_terms', 'start_now', 'dynadot_terms', 'icann_registrant_rights'], 'total_cents' => 1199];
    $key = ['Idempotency-Key' => 'tour-1'];
    $ds = ['key_tag' => 1, 'algorithm' => 13, 'digest_type' => 2, 'digest' => str_repeat('ab', 32)];
    $elsewhere = function (): void {
        test()->zone->records()->delete();
        test()->zone->delete();
        test()->domain->nameservers()->delete();
    };

    return [
        'getAccount' => fn () => callApi('GET', '/account'),
        'listDomains' => fn () => callApi('GET', '/domains'),
        'getDomain' => fn () => callApi('GET', '/domains/oma-nimi.com'),
        'listChanges' => function () {
            callApi('PUT', '/domains/oma-nimi.com/lock', ['locked' => false]);

            return callApi('GET', '/domains/oma-nimi.com/changes');
        },
        'getChange' => function () {
            $change = callApi('PUT', '/domains/oma-nimi.com/lock', ['locked' => false])->json('data.id');

            return callApi('GET', "/domains/oma-nimi.com/changes/{$change}");
        },
        'setNameservers' => fn () => callApi('PUT', '/domains/oma-nimi.com/nameservers', ['nameservers' => [['host' => 'ns1.muualla.net'], ['host' => 'ns2.muualla.net']]]),
        'addDsRecord' => function () use ($elsewhere, $ds) {
            $elsewhere();

            return callApi('POST', '/domains/oma-nimi.com/ds-records', $ds);
        },
        'removeDsRecord' => function () use ($elsewhere, $ds) {
            $elsewhere();
            callApi('POST', '/domains/oma-nimi.com/ds-records', $ds);

            return callApi('DELETE', '/domains/oma-nimi.com/ds-records/'.test()->domain->dsRecords()->sole()->id);
        },
        'setLock' => fn () => callApi('PUT', '/domains/oma-nimi.com/lock', ['locked' => false]),
        'setAutoRenew' => fn () => callApi('PUT', '/domains/oma-nimi.com/auto-renew', ['auto_renew' => false]),
        'setPrivacy' => function () {
            test()->domain->tld()->update(['supports_privacy' => true]);

            return callApi('PUT', '/domains/oma-nimi.com/privacy', ['hidden' => true]);
        },
        'requestTransferKey' => fn () => callApi('POST', '/domains/oma-nimi.com/transfer-key'),
        'getTransferKey' => function () {
            callApi('POST', '/domains/oma-nimi.com/transfer-key');

            return callApi('GET', '/domains/oma-nimi.com/transfer-key');
        },
        'listContacts' => fn () => callApi('GET', '/contacts'),
        'getContact' => fn () => callApi('GET', '/contacts/'.test()->holder->id),
        'createContact' => fn () => callApi('POST', '/contacts', [
            'type' => 'person', 'first_name' => 'Liisa', 'last_name' => 'Uusi', 'email' => 'liisa@example.org', 'phone' => '+358401234567',
            'address_line1' => 'Katu 1', 'postal_code' => '00100', 'city' => 'Helsinki', 'country_code' => 'fi',
        ]),
        'updateContact' => fn () => callApi('PATCH', '/contacts/'.test()->holder->id, ['city' => 'Turku']),
        'checkAvailability' => fn () => callApi('GET', '/availability?domains=uusi-nimi.com'),
        'listEndings' => fn () => callApi('GET', '/endings'),
        'getEnding' => fn () => callApi('GET', '/endings/com'),
        'listAgreements' => fn () => callApi('GET', '/agreements?endings=com,fi'),
        'listOrders' => function () use ($order, $key) {
            callApi('POST', '/orders/renew', $order(['domains' => ['oma-nimi.com']]), $key);

            return callApi('GET', '/orders');
        },
        'getOrder' => function () use ($order, $key) {
            $id = callApi('POST', '/orders/renew', $order(['domains' => ['oma-nimi.com']]), $key)->json('data.id');

            return callApi('GET', "/orders/{$id}");
        },
        'registerDomains' => fn () => callApi('POST', '/orders/register', $order(['domains' => [['name' => 'uusi-nimi.com']], 'contact_id' => test()->holder->id]), $key),
        'renewDomains' => fn () => callApi('POST', '/orders/renew', $order(['domains' => ['oma-nimi.com']]), $key),
        'transferDomains' => function () use ($order, $key) {
            test()->registry->transferable('muualta.com', 'AVAIN-1');
            test()->domain->tld->costs()->create(['action' => 'transfer', 'years' => 1, 'cost_cents' => 900, 'currency' => 'EUR', 'source' => 'manual']);

            return callApi('POST', '/orders/transfer', $order(['domains' => [['name' => 'muualta.com', 'transfer_key' => 'AVAIN-1']], 'contact_id' => test()->holder->id]), $key);
        },
        'listZones' => fn () => callApi('GET', '/zones'),
        'createZone' => fn () => callApi('POST', '/zones', ['domain' => 'oma-nimi.com']),
        'getZone' => fn () => callApi('GET', '/zones/oma-nimi.com'),
        'deleteZone' => function () {
            test()->domain->nameservers()->delete();

            return callApi('DELETE', '/zones/oma-nimi.com');
        },
        'setDnssec' => fn () => callApi('PUT', '/zones/oma-nimi.com/dnssec', ['on' => true]),
        'listRecords' => fn () => callApi('GET', '/zones/oma-nimi.com/records'),
        'createRecord' => fn () => callApi('POST', '/zones/oma-nimi.com/records', ['name' => 'www', 'type' => 'A', 'value' => '203.0.113.10']),
        'getRecord' => fn () => callApi('GET', '/zones/oma-nimi.com/records/'.test()->zone->records()->firstOrFail()->id),
        'updateRecord' => fn () => callApi('PUT', '/zones/oma-nimi.com/records/'.test()->zone->records()->where('name', '_dmarc')->sole()->id, ['name' => '_dmarc', 'type' => 'TXT', 'value' => 'v=DMARC1; p=none;', 'ttl' => 300]),
        'deleteRecord' => fn () => callApi('DELETE', '/zones/oma-nimi.com/records/'.test()->zone->records()->firstOrFail()->id),
        'listTemplates' => fn () => callApi('GET', '/dns-templates'),
        'getTemplate' => fn () => callApi('GET', '/dns-templates/google-workspace'),
        'applyTemplate' => fn () => callApi('POST', '/zones/oma-nimi.com/templates/caa-letsencrypt', []),
        'listZoneChanges' => fn () => callApi('GET', '/zones/oma-nimi.com/history'),
        'undoZoneChange' => function () {
            callApi('POST', '/zones/oma-nimi.com/records', ['name' => 'www', 'type' => 'A', 'value' => '203.0.113.10']);

            return callApi('POST', '/zones/oma-nimi.com/history/'.DnsZoneChange::query()->latest('id')->firstOrFail()->getAttribute('uuid').'/undo');
        },
        'getCredit' => fn () => callApi('GET', '/credit'),
        'listCreditEntries' => fn () => callApi('GET', '/credit/entries'),
        'listInvoices' => function () use ($order, $key) {
            callApi('POST', '/orders/renew', $order(['domains' => ['oma-nimi.com']]), $key);

            return callApi('GET', '/invoices');
        },
        'getInvoice' => function () use ($order, $key) {
            callApi('POST', '/orders/renew', $order(['domains' => ['oma-nimi.com']]), $key);

            return callApi('GET', '/invoices/'.Invoice::query()->sole()->full_number);
        },
        'downloadInvoice' => function () use ($order, $key) {
            callApi('POST', '/orders/renew', $order(['domains' => ['oma-nimi.com']]), $key);

            return callApi('GET', '/invoices/'.Invoice::query()->sole()->full_number.'/pdf');
        },
    ];
}

it('answers every call as it is described', function (string $id) {
    apiWorld();
    $endpoint = Endpoints::of("api.v1.{$id}");
    $response = apiTour()[$id]();

    expect($response->getStatusCode())->toBeLessThan(300, (string) $response->getContent())
        ->and(array_keys($endpoint->answers))->toContain($response->getStatusCode())
        ->and($response->headers->get('X-Request-Id'))->toMatch('/^[0-9a-f-]{36}$/')
        ->and($response->headers->get('Cache-Control'))->toContain('no-store')
        ->and($response->headers->get('RateLimit-Remaining'))->toBeString();

    // A list that has something in it shows its shape; an empty one shows nothing.
    if ($endpoint->isPaged() || str_ends_with((string) $endpoint->answers[$response->getStatusCode()], '[]')) {
        expect($response->json('data'))->not->toBe([]);
    }
})->with(fn (): array => array_keys(apiTour()));

it('has a call to every endpoint in the tour', function () {
    expect(array_keys(apiTour()))->toBe(array_map(fn (Endpoint $endpoint): string => $endpoint->id, Endpoints::all()));
});

it('turns away every call without a token, and with every scope but the one it needs', function () {
    apiWorld();
    config()->set('northname.api.calls_per_token', 10000);
    config()->set('northname.api.calls_per_account', 10000);
    config()->set('northname.api.wrong_tokens_per_minute', 10000);

    foreach (Endpoints::all() as $endpoint) {
        $address = Examples::address($endpoint);

        expect(callApi($endpoint->method, $address, $endpoint->sample, token: 'api_vaara')->json('error.code'))->toBe('unauthenticated', $endpoint->id);

        if ($endpoint->scopes === []) {
            continue;
        }

        $others = array_values(array_filter(ApiScope::cases(), fn (ApiScope $scope): bool => ! in_array($scope, $endpoint->scopes, true)));
        $refused = callApi($endpoint->method, $address, $endpoint->sample, token: apiToken($this->user, $this->account, $others))->assertForbidden();

        expect($refused->json('error.code'))->toBe('missing_scope', $endpoint->id)
            ->and($refused->json('error.details.scopes'))->toBe(array_column($endpoint->scopes, 'value'));

        // Any one of them opens the door: whatever stands behind it, it isn't this.
        foreach ($endpoint->scopes as $scope) {
            expect(callApi($endpoint->method, $address, $endpoint->sample, token: apiToken($this->user, $this->account, [$scope]))->json('error.code'))->not->toBe('missing_scope');
        }
    }

    expect(Order::query()->exists())->toBeFalse()
        ->and($this->registry->callCount('setNameservers'))->toBe(1);
});

it('knows nothing but our own names for what registries do', function () {
    // A kind of registry work that customers hear about has to have a name here, and the others must not be shown.
    $shown = array_keys(ChangeResource::OPERATIONS);
    $ownChecks = [RegistryOperationType::Check, RegistryOperationType::Info, RegistryOperationType::Sync, RegistryOperationType::TransferStatus, RegistryOperationType::TransferAwayStatus];

    expect([...$shown, ...array_column($ownChecks, 'value')])->toEqualCanonicalizing(array_column(RegistryOperationType::cases(), 'value'))
        ->and(array_values(array_diff(ChangeResource::OPERATIONS, ChangeResource::KINDS)))->toBe([]);
});

it('speaks English whatever language the page is in', function () {
    Locales::apply('fi');

    expect(OpenApi::document()['info']['description'])->toStartWith('Domains, DNS')
        ->and($this->get('/api/v1/openapi.json')->getContent())->toContain('Read transfer keys, with which')
        ->and(Shape::named('Order'))->toBe(['$ref' => '#/components/schemas/Order']);
});
