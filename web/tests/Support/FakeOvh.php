<?php

namespace Tests\Support;

use App\Settings\SettingsRepository;
use Carbon\CarbonImmutable;
use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * A stand-in for OVH's API (P28), answering every call the adapter makes from state held in memory: the domains in
 * the account, their nameservers, locks, DS records and the tasks OVH is running for them.
 *
 * It behaves the way OVH does, including the parts that matter: an order is accepted and the registry work becomes
 * a **task**, prices come from the cart, and a domain that is not in the account answers 404.
 */
class FakeOvh
{
    /** @var array<string, array{expires: string, created: string, nameservers: list<string>, locked: bool, ds: list<array<string, mixed>>, auth_code: string}> */
    public array $domains = [];

    /** @var list<string> Names that are registered to somebody else. */
    public array $taken = [];

    /** @var array<int, array{id: int, status: string, function: string, domain: string}> */
    public array $tasks = [];

    /** How OVH finishes its tasks: at once, or only when the poller is told to. */
    public bool $finishTasksAtOnce = true;

    /** The euro price the cart quotes for whatever is in it, and what a renewal would cost. */
    public float $price = 1.99;

    public float $renewPrice = 2.99;

    /** The registry phase OVH reports: `ga` is general availability. */
    public string $phase = 'ga';

    /** OVH refuses to answer about payment methods. */
    public bool $paymentMethodsFail = false;

    /** @var array<string, bool> Domains whose OVH service renews by itself (`serviceInfos` → `renew.automatic`). */
    public array $automaticRenewal = [];

    /** @var list<string> Domains in the account whose own endpoints answer with a server error. */
    public array $unreadable = [];

    /**
     * The account's payment methods, keyed by id, as `/me/payment/method/{id}` returns them.
     *
     * @var array<int, array<string, mixed>>
     */
    public array $paymentMethods = [
        13123415 => [
            'paymentMethodId' => 13123415,
            'paymentType' => 'CREDIT_CARD',
            'paymentSubType' => 'MASTERCARD',
            'label' => 'XXXXXXXXXXXX4395',
            'status' => 'VALID',
            'default' => true,
            'expirationDate' => '2028-06-30T12:00:00.000Z',
        ],
    ];

    /** @var list<array{method: string, path: string}> */
    public array $credentialRules = [
        ['method' => 'GET', 'path' => '/*'],
        ['method' => 'POST', 'path' => '/*'],
        ['method' => 'PUT', 'path' => '/*'],
        ['method' => 'DELETE', 'path' => '/*'],
    ];

    /** @var list<array{method: string, path: string}> Every call the adapter made. */
    public array $calls = [];

    /** @var list<string> */
    private array $silent = [];

    /** @var array<int, array{domain: string, action: string, years: int, nameservers: list<string>}> */
    private array $pendingItems = [];

    private int $nextId = 1000;

    /**
     * Fills in the OVH settings and starts answering OVH's endpoints.
     */
    public static function install(): self
    {
        $fake = new self;

        $settings = app(SettingsRepository::class);
        $settings->set('registries', 'ovh_application_key', 'test-application-key', null);
        $settings->set('registries', 'ovh_application_secret', 'test-application-secret', null, secret: true);
        $settings->set('registries', 'ovh_consumer_key', 'test-consumer-key', null, secret: true);
        $settings->set('registries', 'ovh_api_host', 'https://api.eu.ovhcloud.test/v1', null);
        $settings->set('registries', 'ovh_subsidiary', 'FI', null);
        $settings->set('registries', 'ovh_account_nic', 'nn12345-ovh', null);

        Http::fake(fn (Request $request) => $fake->answer($request));

        return $fake;
    }

    public function taken(string ...$domains): self
    {
        $this->taken = [...$this->taken, ...$domains];

        return $this;
    }

    /**
     * Names OVH offers nothing for, neither to register nor to transfer them.
     */
    public function silentAbout(string ...$domains): self
    {
        $this->silent = [...$this->silent, ...$domains];

        return $this;
    }

    /**
     * Marks every task as done, the way OVH does once the registry has answered.
     */
    public function completeTasks(): void
    {
        foreach ($this->tasks as $id => $task) {
            if ($this->tasks[$id]['status'] !== 'done') {
                $this->tasks[$id]['status'] = 'done';
                $this->applyTask($task);
            }
        }
    }

    /**
     * OVH gave up on every open task.
     */
    public function failTasks(): void
    {
        foreach ($this->tasks as $id => $task) {
            if ($this->tasks[$id]['status'] !== 'done') {
                $this->tasks[$id]['status'] = 'error';
            }
        }
    }

    /**
     * @return Response|PromiseInterface
     */
    public function answer(Request $request)
    {
        $url = (string) parse_url($request->url(), PHP_URL_PATH);
        $query = [];
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
        $path = (string) preg_replace('#^/v1#', '', $url);
        $method = strtoupper($request->method());
        $body = json_decode($request->body() ?: '{}', true);
        $body = is_array($body) ? $body : [];

        $this->calls[] = ['method' => $method, 'path' => $path];

        return $this->route($method, $path, $query, $body);
    }

    /**
     * @param  array<string, mixed>  $query
     * @param  array<string, mixed>  $body
     * @return Response|PromiseInterface
     */
    private function route(string $method, string $path, array $query, array $body)
    {
        if ($path === '/auth/time') {
            return Http::response((string) time(), 200, ['Content-Type' => 'text/plain']);
        }

        if ($path === '/auth/currentCredential') {
            return Http::response(['rules' => $this->credentialRules, 'status' => 'validated']);
        }

        if ($path === '/me') {
            return Http::response(['nichandle' => 'nn12345-ovh', 'email' => 'kaisa@northname.example']);
        }

        if ($path === '/me/contact' && $method === 'POST') {
            return Http::response(['id' => $this->nextId++]);
        }

        if (preg_match('#^/me/contact/\d+$#', $path) === 1) {
            return Http::response([]);
        }

        if ($path === '/me/ovhAccount') {
            return Http::response([]);
        }

        if ($path === '/me/payment/method') {
            // OVH only accepts an upper-case status and answers 400 otherwise, which once looked like an empty list.
            if ($this->paymentMethodsFail || (isset($query['status']) && $query['status'] !== mb_strtoupper((string) $query['status']))) {
                return Http::response(['message' => "Parameter status isn't formatted correctly", 'class' => 'Client::BadRequest'], 400);
            }

            return Http::response(array_keys($this->paymentMethods));
        }

        if (preg_match('#^/me/payment/method/(\d+)$#', $path, $found) === 1) {
            $method = $this->paymentMethods[(int) $found[1]] ?? null;

            return $method === null
                ? Http::response(['message' => 'Not found', 'class' => 'Client::NotFound'], 404)
                : Http::response($method);
        }

        if ($path === '/order/catalog/public/domain') {
            return Http::response($this->catalogue());
        }

        if (str_starts_with($path, '/order/cart')) {
            return $this->cart($method, $path, $query, $body);
        }

        if (str_starts_with($path, '/domain')) {
            return $this->domain($method, $path, $body);
        }

        return Http::response(['message' => 'Not found', 'class' => 'Client::NotFound'], 404);
    }

    /**
     * @param  array<string, mixed>  $query
     * @param  array<string, mixed>  $body
     * @return Response|PromiseInterface
     */
    private function cart(string $method, string $path, array $query, array $body)
    {
        if ($path === '/order/cart' && $method === 'POST') {
            return Http::response(['cartId' => 'cart-'.$this->nextId++]);
        }

        if (preg_match('#^/order/cart/[^/]+/assign$#', $path) === 1) {
            return Http::response([]);
        }

        if (preg_match('#^/order/cart/[^/]+/domain$#', $path) === 1 && $method === 'GET') {
            $domain = (string) ($query['domain'] ?? '');

            return Http::response($this->offers($domain));
        }

        if (preg_match('#^/order/cart/[^/]+/domain$#', $path) === 1 && $method === 'POST') {
            $domain = (string) ($body['domain'] ?? '');
            $offer = (string) ($body['offerId'] ?? 'offer-create');

            if ($offer === 'offer-create' && in_array($domain, $this->taken, true)) {
                return Http::response(['message' => 'The domain is not available', 'class' => 'Client::BadRequest'], 400);
            }

            $itemId = $this->nextId++;
            $years = preg_match('/^P(\d+)Y$/', (string) ($body['duration'] ?? 'P1Y'), $found) === 1 ? (int) $found[1] : 1;

            $this->pendingItems[$itemId] = [
                'domain' => $domain,
                'action' => str_replace('offer-', '', $offer),
                'years' => $years,
                'nameservers' => [],
            ];

            return Http::response(['itemId' => $itemId, 'domain' => $domain]);
        }

        if (preg_match('#^/order/cart/[^/]+/item/(\d+)/configuration$#', $path, $matches) === 1) {
            $itemId = (int) $matches[1];
            $label = (string) ($body['label'] ?? '');

            if ($label === 'DNS' && isset($this->pendingItems[$itemId])) {
                $hosts = [];

                foreach ((array) ($body['value'] ?? []) as $entry) {
                    if (is_array($entry) && is_string($entry['host'] ?? null)) {
                        $hosts[] = $entry['host'];
                    }
                }

                $this->pendingItems[$itemId]['nameservers'] = $hosts;
            }

            return Http::response(['id' => $this->nextId++, 'label' => $label]);
        }

        if (preg_match('#^/order/cart/[^/]+/checkout$#', $path) === 1 && $method === 'GET') {
            // OVH quotes the whole period, as `tld_costs` stores it.
            $years = array_sum(array_column($this->pendingItems, 'years')) ?: 1;

            return Http::response(['prices' => ['withoutTax' => ['value' => round($this->price * $years, 2), 'currencyCode' => 'EUR']]]);
        }

        if (preg_match('#^/order/cart/[^/]+/checkout$#', $path) === 1 && $method === 'POST') {
            return Http::response(['orderId' => $this->nextId++, 'prices' => ['withoutTax' => ['value' => $this->price]]] + $this->placeOrder());
        }

        return Http::response(['message' => 'Not found', 'class' => 'Client::NotFound'], 404);
    }

    /**
     * Checking out turns every item into a task, exactly as OVH does.
     *
     * @return array<string, mixed>
     */
    private function placeOrder(): array
    {
        foreach ($this->pendingItems as $item) {
            $taskId = $this->nextId++;
            $this->tasks[$taskId] = [
                'id' => $taskId,
                'status' => $this->finishTasksAtOnce ? 'done' : 'todo',
                'function' => 'domain_'.$item['action'],
                'domain' => $item['domain'],
                'years' => $item['years'],
                'nameservers' => $item['nameservers'],
            ];

            if ($this->finishTasksAtOnce) {
                $this->applyTask($this->tasks[$taskId]);
            }
        }

        $this->pendingItems = [];

        return [];
    }

    /**
     * What OVH's task actually does once the registry has answered.
     *
     * @param  array<string, mixed>  $task
     */
    private function applyTask(array $task): void
    {
        $domain = (string) $task['domain'];
        $years = (int) ($task['years'] ?? 1);

        if ($task['function'] === 'domain_renew' && isset($this->domains[$domain])) {
            $this->domains[$domain]['expires'] = CarbonImmutable::parse($this->domains[$domain]['expires'])
                ->addYearsNoOverflow($years)
                ->toIso8601String();

            return;
        }

        if (in_array($task['function'], ['domain_create', 'domain_transfer'], true)) {
            $nameservers = $task['nameservers'] ?? [];
            $this->createDomain($domain, is_array($nameservers) ? $nameservers : [], $years);
        }
    }

    /**
     * @param  list<string>  $nameservers
     */
    public function createDomain(string $domain, array $nameservers = [], int $years = 1): void
    {
        if (isset($this->domains[$domain])) {
            return;
        }

        $this->domains[$domain] = [
            'created' => now()->toIso8601String(),
            'expires' => now()->addYears($years)->toIso8601String(),
            'nameservers' => $nameservers === [] ? ['ns1.northname.example', 'ns2.northname.example'] : $nameservers,
            'locked' => false,
            'ds' => [],
            'auth_code' => 'AUTH-'.strtoupper(substr(md5($domain), 0, 10)),
        ];
    }

    /**
     * @param  array<string, mixed>  $body
     * @return Response|PromiseInterface
     */
    private function domain(string $method, string $path, array $body)
    {
        if ($path === '/domain') {
            return Http::response(array_keys($this->domains));
        }

        if (preg_match('#^/domain/([^/]+)(/.*)?$#', $path, $matches) !== 1) {
            return Http::response(['message' => 'Not found', 'class' => 'Client::NotFound'], 404);
        }

        $domain = rawurldecode($matches[1]);
        $rest = $matches[2] ?? '';
        $known = isset($this->domains[$domain]);

        // Tasks are readable even before the domain is, which is how a registration in progress is followed.
        if (str_starts_with($rest, '/task')) {
            return $this->task($domain, $rest);
        }

        if (! $known) {
            return Http::response(['message' => 'This service does not exist', 'class' => 'Client::NotFound'], 404);
        }

        if (in_array($domain, $this->unreadable, true)) {
            return Http::response(['message' => 'Internal server error', 'class' => 'Server::InternalServerError'], 500);
        }

        return match (true) {
            $rest === '' && $method === 'GET' => Http::response([
                'domain' => $domain,
                'state' => 'ok',
                'transferLockStatus' => $this->domains[$domain]['locked'] ? 'locked' : 'unlocked',
            ]),
            $rest === '' && $method === 'PUT' => $this->setLock($domain, $body),
            $rest === '/serviceInfos' => Http::response([
                'creation' => $this->domains[$domain]['created'],
                'expiration' => $this->domains[$domain]['expires'],
                'renew' => [
                    'automatic' => $this->automaticRenewal[$domain] ?? false,
                    'deleteAtExpiration' => false,
                    'forced' => false,
                    'manualPayment' => false,
                    'period' => null,
                ],
            ]),
            // A string-typed OVH endpoint answers with a JSON string, not with plain text.
            $rest === '/authInfo' => Http::response(json_encode($this->domains[$domain]['auth_code']), 200, ['Content-Type' => 'application/json']),
            $rest === '/nameServer' => Http::response(array_keys($this->domains[$domain]['nameservers'])),
            preg_match('#^/nameServer/(\d+)$#', $rest, $found) === 1 => Http::response([
                'id' => (int) $found[1],
                'host' => $this->domains[$domain]['nameservers'][(int) $found[1]] ?? '',
            ]),
            $rest === '/nameServers/update' => $this->setNameservers($domain, $body),
            $rest === '/dsRecord' && $method === 'GET' => Http::response(array_keys($this->domains[$domain]['ds'])),
            preg_match('#^/dsRecord/(\d+)$#', $rest, $found) === 1 => Http::response(
                $this->domains[$domain]['ds'][(int) $found[1]] ?? ['message' => 'Not found'],
                isset($this->domains[$domain]['ds'][(int) $found[1]]) ? 200 : 404,
            ),
            $rest === '/dsRecord' && $method === 'POST' => $this->setDs($domain, $body),
            $rest === '/changeContact' => Http::response(['id' => $this->newTask($domain, 'contactChange')]),
            default => Http::response(['message' => 'Not found', 'class' => 'Client::NotFound'], 404),
        };
    }

    /**
     * @return Response|PromiseInterface
     */
    private function task(string $domain, string $rest)
    {
        $tasks = array_values(array_filter($this->tasks, fn (array $task): bool => $task['domain'] === $domain));

        if ($rest === '/task' || str_starts_with($rest, '/task?')) {
            return Http::response(array_map(fn (array $task): int => $task['id'], $tasks));
        }

        if (preg_match('#^/task/(\d+)$#', $rest, $found) === 1) {
            $id = (int) $found[1];

            return isset($this->tasks[$id])
                ? Http::response($this->tasks[$id])
                : Http::response(['message' => 'Not found', 'class' => 'Client::NotFound'], 404);
        }

        return Http::response(['message' => 'Not found', 'class' => 'Client::NotFound'], 404);
    }

    /**
     * @param  array<string, mixed>  $body
     * @return Response|PromiseInterface
     */
    private function setLock(string $domain, array $body)
    {
        $this->domains[$domain]['locked'] = (string) ($body['transferLockStatus'] ?? 'unlocked') === 'locked';

        return Http::response([]);
    }

    /**
     * @param  array<string, mixed>  $body
     * @return Response|PromiseInterface
     */
    private function setNameservers(string $domain, array $body)
    {
        $hosts = [];

        foreach ((array) ($body['nameServers'] ?? []) as $entry) {
            if (is_array($entry) && is_string($entry['host'] ?? null)) {
                $hosts[] = $entry['host'];
            }
        }

        $this->domains[$domain]['nameservers'] = $hosts;

        return Http::response(['id' => $this->newTask($domain, 'nameserverUpdate')]);
    }

    /**
     * @param  array<string, mixed>  $body
     * @return Response|PromiseInterface
     */
    private function setDs(string $domain, array $body)
    {
        $records = [];

        foreach ((array) ($body['keys'] ?? []) as $key) {
            if (! is_array($key)) {
                continue;
            }

            $id = $this->nextId++;
            $records[$id] = [
                'id' => $id,
                'tag' => (int) ($key['tag'] ?? 0),
                'algorithm' => (int) ($key['algorithm'] ?? 13),
                'flags' => (int) ($key['flags'] ?? 257),
                'publicKey' => (string) ($key['publicKey'] ?? ''),
            ];
        }

        $this->domains[$domain]['ds'] = $records;

        return Http::response(['id' => $this->newTask($domain, 'dnssecUpdate')]);
    }

    private function newTask(string $domain, string $function): int
    {
        $id = $this->nextId++;
        $this->tasks[$id] = [
            'id' => $id,
            'status' => $this->finishTasksAtOnce ? 'done' : 'todo',
            'function' => $function,
            'domain' => $domain,
        ];

        return $id;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function offers(string $domain): array
    {
        if (in_array($domain, $this->silent, true)) {
            return [];
        }

        if (isset($this->domains[$domain])) {
            // A name already in the account can be renewed, and OVH also offers a transfer of it.
            return [
                $this->offer($domain, 'renew', 'offer-renew'),
                $this->offer($domain, 'transfer', 'offer-transfer'),
            ];
        }

        if (in_array($domain, $this->taken, true)) {
            // Held by somebody else: nothing to create, but it can be transferred in with its auth code.
            return [$this->offer($domain, 'transfer', 'offer-transfer')];
        }

        return [$this->offer($domain, 'create', 'offer-create')];
    }

    /**
     * An offer the way OVH really shapes one: the phase is `ga` for general availability, and the price is a list of
     * labelled amounts rather than a single number.
     *
     * @return array<string, mixed>
     */
    private function offer(string $domain, string $action, string $offerId): array
    {
        return [
            'domain' => $domain,
            'action' => $action,
            'orderable' => true,
            'offerId' => $offerId,
            'offer' => 'gold',
            'phase' => $this->phase,
            'duration' => ['P1Y', 'P2Y', 'P3Y'],
            'prices' => [
                ['label' => 'PRICE', 'price' => ['currencyCode' => 'EUR', 'text' => $this->price.' €', 'value' => $this->price]],
                ['label' => 'RENEW', 'price' => ['currencyCode' => 'EUR', 'text' => $this->renewPrice.' €', 'value' => $this->renewPrice]],
            ],
        ];
    }

    /**
     * OVH's real catalogue shape: prices in micro-units, periods as an interval and a unit, and **registration and
     * renewal both under `create-default`**, told apart by the phase (0 = the first period, 1 = every one after).
     *
     * @return array<string, mixed>
     */
    private function catalogue(): array
    {
        return [
            'plans' => [
                [
                    'planCode' => 'ovh',
                    'pricings' => [
                        ['mode' => 'create-default', 'phase' => 0, 'interval' => 12, 'intervalUnit' => 'month', 'price' => 199000000],
                        ['mode' => 'create-default', 'phase' => 1, 'interval' => 12, 'intervalUnit' => 'month', 'price' => 299000000],
                        ['mode' => 'create-default', 'phase' => 0, 'interval' => 24, 'intervalUnit' => 'month', 'price' => 398000000],
                        ['mode' => 'transfer-default', 'phase' => 0, 'interval' => 12, 'intervalUnit' => 'month', 'price' => 299000000],
                        // A premium price belongs to one name, not to the ending, so it is skipped.
                        ['mode' => 'create-premium', 'phase' => 0, 'interval' => 12, 'intervalUnit' => 'month', 'price' => 9900000000],
                        // A period that is not whole years is skipped.
                        ['mode' => 'create-default', 'phase' => 0, 'interval' => 6, 'intervalUnit' => 'month', 'price' => 120000000],
                    ],
                ],
                ['planCode' => 'shop', 'pricings' => [['mode' => 'create-default', 'phase' => 0, 'interval' => 12, 'intervalUnit' => 'month', 'price' => 2500000000]]],
            ],
        ];
    }
}
