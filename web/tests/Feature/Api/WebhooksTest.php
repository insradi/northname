<?php

use App\Api\Spec\Shapes;
use App\Api\Webhooks\CurlTransport;
use App\Api\Webhooks\Deliveries;
use App\Api\Webhooks\Signature;
use App\Api\Webhooks\WebhookAddress;
use App\Api\Webhooks\WebhookProblem;
use App\Billing\ManualRefunds;
use App\ClientArea\ClientAreaProblem;
use App\Dns\DnsHosting;
use App\Dns\Records\RecordInput;
use App\Enums\AccountRole;
use App\Enums\DnsRecordType;
use App\Enums\PaymentGateway;
use App\Enums\PriceAction;
use App\Enums\WebhookDeliveryStatus;
use App\Enums\WebhookEventType;
use App\Health\Dns\DnsLookup;
use App\Health\Dns\FakeDnsLookup;
use App\Models\AuditLog;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentRequest;
use App\Models\TldCost;
use App\Models\User;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use App\Models\WebhookEvent;
use App\Notifications\SecurityAlert;
use App\Notifications\WebhookSwitchedOff;
use App\Payments\PaymentSettlement;
use App\Registry\RegistryError;
use App\Renewals\RenewalNotices;
use App\Security\SecurityAlerts;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Notification;
use Illuminate\Testing\TestResponse;
use Symfony\Component\Process\Process;
use Tests\Support\ApiContract;
use Tests\Support\FakeWebhookTransport;

/*
 * P74: webhooks: what they are told and when, that a delivery can be trusted, that it is tried again and in the end given up, and
 * that nobody can use us to knock on doors inside our own network.
 */

beforeEach(function () {
    Notification::fake();
    apiWorld();
    $this->server = FakeWebhookTransport::install('shop.example.com', 'uusi.example.com');
});

/**
 * A webhook of the account's that hears everything, or only these events.
 */
function webhook(string ...$events): WebhookEndpoint
{
    return test()->account->webhooks()->create([
        'created_by' => test()->user->id,
        'url' => 'https://shop.example.com/hooks',
        'events' => $events === [] ? array_column(WebhookEventType::choices(), 'value') : $events,
        'secret' => 'whsec_'.base64_encode(str_repeat('k', 32)),
        'enabled' => true,
    ]);
}

/**
 * @param  array<string, mixed>  $body
 */
function orderFromCredit(string $kind, array $body): TestResponse
{
    return callApi('POST', "/orders/{$kind}", $body + ['accept' => ['our_terms', 'dynadot_terms', 'icann_registrant_rights', 'start_now'], 'total_cents' => 1199]
        + ($kind === 'renew' ? [] : ['contact_id' => test()->holder->id]), ['Idempotency-Key' => uniqid('', true)]);
}

it('tells what happens to orders, domains, DNS and money, in the shapes that are described', function () {
    webhook();
    TldCost::factory()->for($this->domain->tld)->create(['action' => PriceAction::Transfer, 'years' => 1, 'cost_cents' => 900]);

    // A registration, a renewal and a transfer that go through, and one of each that doesn't.
    $order = orderFromCredit('register', ['domains' => [['name' => 'uusi.com']]])->json('data');
    orderFromCredit('renew', ['domains' => ['oma-nimi.com']]);
    $this->registry->transferable('muualta.com', 'AVAIN');
    orderFromCredit('transfer', ['domains' => [['name' => 'muualta.com', 'transfer_key' => 'AVAIN']]]);
    $this->registry->completeTransfer('muualta.com');
    $this->artisan('registry:poll-transfers')->assertSuccessful();

    foreach (['register' => ['domains' => [['name' => 'eionnistu.com']]], 'renew' => ['domains' => ['uusi.com']]] as $kind => $body) {
        $this->registry->failNext($kind, RegistryError::permanent('refused', 'For staff only.'));
        orderFromCredit($kind, $body);
    }

    $this->registry->transferable('kiinni.com', 'AVAIN');
    orderFromCredit('transfer', ['domains' => [['name' => 'kiinni.com', 'transfer_key' => 'VÄÄRÄ']]]);

    callApi('POST', '/zones/oma-nimi.com/records', ['name' => 'www', 'type' => 'A', 'value' => '203.0.113.1'])->assertCreated();

    // Money from outside, and some of it back.
    $request = PaymentRequest::create(['account_id' => $this->account->id, 'gateway' => PaymentGateway::BankTransfer, 'status' => 'open', 'amount_cents' => 5000]);
    app(PaymentSettlement::class)->receive($request, 5000, 'PANKKI-1');
    app(ManualRefunds::class)->toCredit(Payment::query()->where('gateway_reference', 'PANKKI-1')->sole(), 1000, 'Goodwill, for staff only.', User::factory()->create(['is_staff' => true]));

    $sent = $this->server->types();
    $of = fn (string $type): array => $this->server->of($type);

    expect(array_values(array_unique($sent)))->toEqualCanonicalizing(array_values(array_diff(array_column(WebhookEventType::choices(), 'value'), ['domain.expiring'])))
        ->and($of('order.paid')[0]['data']['order'])->toMatchArray(['id' => $order['id'], 'total_cents' => 1199])
        ->and($of('domain.registered')[0]['data'])->toMatchArray(['order_id' => $order['id']])
        ->and($of('domain.registered')[0]['data']['domain'])->toMatchArray(['name' => 'uusi.com', 'status' => 'active'])
        ->and($of('domain.renewed')[0]['data']['domain']['name'])->toBe('oma-nimi.com')
        ->and($of('domain.transferred')[0]['data']['domain']['name'])->toBe('muualta.com')
        ->and($of('domain.registration_failed')[0]['data']['name'])->toBe('eionnistu.com')
        ->and($of('domain.renewal_failed')[0]['data']['name'])->toBe('uusi.com')
        ->and($of('domain.transfer_failed')[0]['data']['name'])->toBe('kiinni.com')
        // Credit that is spent isn't money that arrives.
        ->and($of('dns.changed')[0]['data'])->toMatchArray(['name' => 'oma-nimi.com'])
        ->and($of('dns.changed')[0]['data']['change'])->toMatchArray(['kind' => 'record_added', 'added' => [['name' => 'www', 'type' => 'A', 'value' => '203.0.113.1', 'ttl' => 3600]]])
        ->and($of('payment.received'))->toHaveCount(1)
        ->and($of('payment.received')[0]['data']['payment'])->toMatchArray(['method' => 'bank_transfer', 'amount_cents' => 5000])
        ->and(end($of('refund.completed')[count($of('refund.completed')) - 1]['data']))->toMatchArray(['method' => 'account_credit', 'amount_cents' => 1000]);

    foreach ($this->server->sent as $delivery) {
        $body = json_decode($delivery['body']);
        expect(ApiContract::problems(Shapes::delivery(WebhookEventType::from($body->type)), $body))->toBe([], $body->type)
            ->and($delivery['body'])->not->toContain('staff only')->not->toContain('AVAIN');
    }
});

it('tells about each reminder on the day the email goes', function () {
    webhook('domain.expiring');
    $this->domain->update(['expires_at' => now()->addDays(29)]);
    app(RenewalNotices::class)->remind($this->domain->refresh());
    app(RenewalNotices::class)->remind($this->domain->refresh());

    $told = $this->server->of('domain.expiring');
    expect($told)->toHaveCount(1)
        ->and($told[0]['data'])->toMatchArray(['notice' => 'before_30'])
        ->and($told[0]['data']['days_left'])->toBeBetween(28, 29)
        ->and(ApiContract::problems(Shapes::delivery(WebhookEventType::DomainExpiring), json_decode($this->server->sent[0]['body'])))->toBe([]);
});

it('tells a webhook only what it listens to, and nothing of other accounts', function () {
    webhook('order.paid');
    webhook('dns.changed')->update(['enabled' => false]);
    [$stranger, , $theirs] = northnameDnsDomain($this->registry, 'muiden.com');
    $record = RecordInput::parse('oma-nimi.com', 'www', DnsRecordType::A, '203.0.113.1', 3600);
    app(DnsHosting::class)->addRecord($this->zone, $this->user, $record);
    app(DnsHosting::class)->addRecord($theirs->dnsZone()->sole(), $stranger, RecordInput::parse('muiden.com', 'www', DnsRecordType::A, '203.0.113.1', 3600));

    expect($this->server->sent)->toBe([])
        ->and(WebhookEvent::query()->exists())->toBeFalse();
});

it('never lets a webhook stand in the way of the thing itself', function () {
    webhook('dns.changed');
    WebhookEvent::creating(fn () => throw new RuntimeException('Broken.'));

    callApi('POST', '/zones/oma-nimi.com/records', ['name' => 'www', 'type' => 'A', 'value' => '203.0.113.1'])->assertCreated();
    expect($this->server->sent)->toBe([]);
});

it('signs each delivery so that the other side can check it', function () {
    $webhook = webhook('dns.changed');
    callApi('POST', '/zones/oma-nimi.com/records', ['name' => 'www', 'type' => 'A', 'value' => '203.0.113.1'])->assertCreated();
    $sent = $this->server->sent[0];
    $event = WebhookEvent::query()->sole();

    // As the documentation tells receivers to do it.
    $verify = function (string $secret) use (&$sent): bool {
        $expected = 'v1,'.base64_encode(hash_hmac('sha256', "{$sent['headers']['webhook-id']}.{$sent['headers']['webhook-timestamp']}.{$sent['body']}", base64_decode(substr($secret, strlen('whsec_'))), true));

        return in_array($expected, explode(' ', $sent['headers']['webhook-signature']), true);
    };

    expect($sent['url'])->toBe('https://shop.example.com/hooks')
        ->and($sent['addresses'])->toBe(['8.8.4.4'])
        ->and($sent['headers']['webhook-id'])->toBe($event->uuid)
        ->and(json_decode($sent['body'], true)['id'])->toBe($event->uuid)
        ->and(abs((int) $sent['headers']['webhook-timestamp'] - now()->getTimestamp()))->toBeLessThan(5)
        ->and($sent['headers']['User-Agent'])->toBe('northname-webhooks/1.0')
        ->and($verify($webhook->secret))->toBeTrue()
        ->and($verify('whsec_'.base64_encode(str_repeat('x', 32))))->toBeFalse()
        // The scheme's own example, so that other people's libraries agree with us.
        ->and(Signature::sign('whsec_MfKQ9r8GKYqrTwjUPD8ILPZIo2LaLaSw', 'msg_p5jXN8AQM9LWM0D4loKWxJek', 1614265330, '{"test": 2432232314}'))->toBe('v1,g0hM9SsE+OTPJTGt/tmIKtSyZlE3uFJELVlNIOLJ1OE=');

    // While a new secret takes over, both are good, and then only the new one.
    $old = $webhook->secret;
    $page = $this->actingAs($this->user, 'web')->post(route('account.webhooks.secret', $webhook))->assertOk()->assertSee('For 24 hours we sign with the old secret too');
    preg_match('/<p class="secret">(whsec_[^<]+)</', $page->getContent(), $shown);
    app(Deliveries::class)->resend(WebhookDelivery::query()->sole());
    $sent = $this->server->sent[1];
    expect($shown[1])->toBe($webhook->refresh()->secret)
        ->and($verify($old) && $verify($shown[1]))->toBeTrue();

    $this->travel(25)->hours();
    app(Deliveries::class)->resend(WebhookDelivery::query()->firstOrFail());
    $sent = $this->server->sent[2];
    expect($verify($shown[1]))->toBeTrue()->and($verify($old))->toBeFalse();
});

it('tries again with longer and longer pauses for a day, and then gives up', function () {
    $this->travelTo(now()->startOfSecond());
    $webhook = webhook('dns.changed');
    $this->server->answer = 500;
    callApi('POST', '/zones/oma-nimi.com/records', ['name' => 'www', 'type' => 'A', 'value' => '203.0.113.1'])->assertCreated();
    $delivery = WebhookDelivery::query()->sole();
    $started = now();
    $waits = [];

    expect($delivery)->status->toBe(WebhookDeliveryStatus::Pending)->attempts->toBe(1)->response_status->toBe(500)->problem->toBe(WebhookProblem::REFUSED)
        ->and($webhook->refresh()->failing_since)->not->toBeNull();

    // Before its time nothing is sent, whoever asks.
    app(Deliveries::class)->attempt($delivery->id);
    $this->artisan('webhooks:deliver')->expectsOutput('Webhooks: 0 deliveries due.');
    expect($this->server->sent)->toHaveCount(1);

    while ($delivery->refresh()->next_attempt_at !== null) {
        $waits[] = (int) round(now()->diffInSeconds($delivery->next_attempt_at));
        $this->travelTo($delivery->next_attempt_at);
        $this->artisan('webhooks:deliver')->assertSuccessful();
    }

    expect($waits)->toBe([60, 300, 900, 3600, 7200, 14400, 28800, 28800])
        ->and($started->diffInHours(now()))->toBeLessThan(24)
        ->and($delivery->status)->toBe(WebhookDeliveryStatus::Failed)
        ->and($this->server->sent)->toHaveCount(9)
        ->and(array_unique(array_column($this->server->sent, 'body')))->toHaveCount(1)
        ->and($webhook->refresh()->enabled)->toBeTrue();
});

it('gets through as soon as the server is well again', function () {
    $webhook = webhook('dns.changed');
    $this->server->answer = WebhookProblem::TIMEOUT;
    callApi('POST', '/zones/oma-nimi.com/records', ['name' => 'www', 'type' => 'A', 'value' => '203.0.113.1'])->assertCreated();
    $delivery = WebhookDelivery::query()->sole();
    expect(WebhookProblem::text($delivery))->toBe('Your server didn’t answer in time.');

    $this->server->answer = 204;
    $this->travel(61)->seconds();
    $this->artisan('webhooks:deliver');

    expect($delivery->refresh())->status->toBe(WebhookDeliveryStatus::Delivered)->attempts->toBe(2)->problem->toBeNull()->next_attempt_at->toBeNull()
        ->and($webhook->refresh())->failing_since->toBeNull()->last_delivered_at->not->toBeNull();
});

it('takes up a try whose worker died, and never sends one twice at a time', function () {
    webhook('dns.changed');
    $this->server->answer = 500;
    callApi('POST', '/zones/oma-nimi.com/records', ['name' => 'www', 'type' => 'A', 'value' => '203.0.113.1'])->assertCreated();
    $delivery = WebhookDelivery::query()->sole();
    $this->travelTo($delivery->next_attempt_at);

    // The second worker asks while the first is still at it.
    $this->server->answer = 200;
    WebhookDelivery::query()->update(['next_attempt_at' => now()->addSeconds(120)]);
    app(Deliveries::class)->attempt($delivery->id);
    expect($this->server->sent)->toHaveCount(1);

    $this->travel(121)->seconds();
    $this->artisan('webhooks:deliver');
    expect($delivery->refresh()->status)->toBe(WebhookDeliveryStatus::Delivered);
});

it('switches a webhook off where nothing has got through for days, and tells its people once', function () {
    $technical = User::factory()->create();
    $billing = User::factory()->create();
    $this->account->users()->attach([$technical->id => ['role' => AccountRole::Technical->value], $billing->id => ['role' => AccountRole::Billing->value]]);
    $webhook = webhook('dns.changed');
    $webhook->update(['failing_since' => now()->subDays(3)->subMinute()]);
    $this->server->answer = 410;
    callApi('POST', '/zones/oma-nimi.com/records', ['name' => 'www', 'type' => 'A', 'value' => '203.0.113.1'])->assertCreated();
    callApi('POST', '/zones/oma-nimi.com/records', ['name' => 'www2', 'type' => 'A', 'value' => '203.0.113.1'])->assertCreated();
    [$first, $second] = WebhookDelivery::query()->orderBy('id')->get()->all();

    // Its last try. One that comes to nothing earlier doesn't switch anything off.
    expect($webhook->refresh()->enabled)->toBeTrue();
    $first->update(['attempts' => 8, 'next_attempt_at' => now()]);
    app(Deliveries::class)->attempt($first->id);

    expect($webhook->refresh())->enabled->toBeFalse()->switched_off_at->not->toBeNull()
        ->and($first->refresh()->status)->toBe(WebhookDeliveryStatus::Failed)
        ->and($second->refresh()->status)->toBe(WebhookDeliveryStatus::Dropped)
        ->and(AuditLog::query()->where('event', 'webhook.switched_off')->exists())->toBeTrue();
    Notification::assertSentTo([$this->user, $technical], fn (WebhookSwitchedOff $email): bool => $email->host === 'shop.example.com' && $email->toMail($this->user)->actionUrl === route('account.webhooks.show', $webhook));
    Notification::assertNotSentTo($billing, WebhookSwitchedOff::class);
    Notification::assertSentToTimes($this->user, WebhookSwitchedOff::class, 1);
});

it('is set up in the client area, tried out, and followed there', function () {
    $this->actingAs($this->user);
    $form = ['url' => 'https://Shop.Example.com/hooks?a=1', 'events' => ['order.paid', 'dns.changed']];
    $made = $this->post(route('account.webhooks.store'), $form)->assertOk()->assertSee('whsec_');
    $webhook = WebhookEndpoint::query()->sole();

    expect($made->headers->get('Cache-Control'))->toContain('no-store')
        ->and($webhook)->url->toBe('https://shop.example.com/hooks?a=1')->events->toBe(['order.paid', 'dns.changed'])->created_by->toBe($this->user->id)
        ->and($webhook->getRawOriginal('secret'))->not->toContain('whsec_');
    Notification::assertSentTo($this->user, fn (SecurityAlert $alert): bool => $alert->kind === SecurityAlerts::WEBHOOK_ADDED && $alert->details['host'] === 'shop.example.com');

    // Loading that page again makes no second one.
    $this->from(route('account.api'))->post(route('account.webhooks.store'), $form)->assertSessionHasErrorsIn('webhook', ['url' => 'There is a webhook for this address already.']);

    $page = route('account.webhooks.show', $webhook);
    $this->get(route('account.api'))->assertOk()->assertSee('https://shop.example.com/hooks?a=1');
    $this->get($page)->assertOk()->assertSee('Nothing has been delivered yet.')->assertDontSee('whsec_');

    $this->post(route('account.webhooks.test', $webhook))->assertRedirect($page);
    expect($this->server->of('webhook.test')[0]['data'])->toBe(['message' => 'Your webhook works.']);
    $this->get($page)->assertSee('webhook.test')->assertSee('Delivered')->assertSee('Last delivered on');

    $this->server->answer = 404;
    $this->post(route('account.webhooks.resend', [$webhook, WebhookDelivery::query()->sole()->uuid]))->assertRedirect($page);
    expect(array_column(array_map(fn (array $sent): array => $sent['headers'], $this->server->sent), 'webhook-id'))->toHaveCount(2)
        ->and($this->server->sent[0]['body'])->toBe($this->server->sent[1]['body']);
    $this->get($page)->assertSee('Your server answered with status 404 instead of 200.')->assertSee('To be tried again')->assertSee('Nothing gets through');

    // Another server hears of the account now, which the owners should know.
    $this->put(route('account.webhooks.update', $webhook), ['url' => 'https://uusi.example.com/', 'events' => ['order.paid']])->assertRedirect($page);
    Notification::assertSentTo($this->user, fn (SecurityAlert $alert): bool => ($alert->details['host'] ?? null) === 'uusi.example.com');

    $this->put(route('account.webhooks.switch', $webhook), ['on' => 0])->assertRedirect($page);
    expect($webhook->refresh())->enabled->toBeFalse()->switched_off_at->toBeNull()
        ->and(WebhookDelivery::query()->where('status', WebhookDeliveryStatus::Dropped->value)->count())->toBe(1);
    $this->put(route('account.webhooks.switch', $webhook), ['on' => 1])->assertRedirect($page);
    expect($webhook->refresh())->enabled->toBeTrue()->failing_since->toBeNull();

    $this->delete(route('account.webhooks.destroy', $webhook))->assertRedirect(route('account.api'));
    expect(WebhookDelivery::query()->exists())->toBeFalse()
        ->and(AuditLog::query()->where('event', 'like', 'webhook.%')->orderBy('id')->pluck('event')->all())
        ->toBe(['webhook.created', 'webhook.changed', 'webhook.switched_off', 'webhook.switched_on', 'webhook.deleted']);
});

it('is for owners and technical members, in their own account', function () {
    $webhook = webhook('order.paid');
    $billing = User::factory()->create();
    $this->account->users()->attach($billing->id, ['role' => AccountRole::Billing->value]);
    $this->actingAs($billing);
    $page = route('account.webhooks.show', $webhook);

    $this->get($page)->assertOk()->assertDontSee('Send a test')->assertDontSee('Remove it');
    $this->from($page)->post(route('account.webhooks.test', $webhook))->assertSessionHasErrorsIn('webhookState', ['on']);
    $this->from($page)->delete(route('account.webhooks.destroy', $webhook))->assertSessionHasErrorsIn('webhookState', ['on']);
    $this->from($page)->post(route('account.webhooks.secret', $webhook))->assertSessionHasErrorsIn('webhookState', ['on']);
    $this->from($page)->post(route('account.webhooks.store'), ['url' => 'https://uusi.example.com/', 'events' => ['order.paid']])->assertSessionHasErrorsIn('webhook', ['url']);
    expect($this->server->sent)->toBe([])->and(WebhookEndpoint::query()->count())->toBe(1);

    [$stranger] = clientAreaDomain($this->registry, 'muiden.com');
    $this->actingAs($stranger);
    $this->get($page)->assertNotFound();
    $this->post(route('account.webhooks.test', $webhook))->assertNotFound();
    $this->delete(route('account.webhooks.destroy', $webhook))->assertNotFound();
});

it('takes only a public web address', function (string $typed, ?string $kept) {
    if ($kept !== null) {
        expect(WebhookAddress::clean($typed))->toBe($kept);
    } else {
        expect(fn () => WebhookAddress::clean($typed))->toThrow(ClientAreaProblem::class);
    }
})->with([
    ['https://shop.example.com', 'https://shop.example.com/'],
    [' https://SHOP.example.com:443/a/b?c=d&e ', 'https://shop.example.com/a/b?c=d&e'],
    ['https://shop.example.com:8443/x', 'https://shop.example.com:8443/x'],
    ['https://päiväkoti.example.com/', 'https://'.idn_to_ascii('päiväkoti.example.com').'/'],
    ['http://shop.example.com/', null],
    ['shop.example.com/hooks', null],
    ['https://shop.example.com:22/', null],
    ['https://user:pass@shop.example.com/', null],
    ['https://shop.example.com/#a', null],
    ['https://203.0.113.7/', null],
    ['https://[2001:db8::1]/', null],
    ['https://localhost/', null],
    ['https://shop.example.com/a b', null],
    ['https://shop.example.com\@evil.example/', null],
    ['ftp://shop.example.com/', null],
    ['https:///hooks', null],
]);

it('connects to nothing inside a private network, whatever a name says', function (string $address, bool $public) {
    expect(WebhookAddress::isPublic($address))->toBe($public);
})->with([
    ['8.8.8.8', true], ['2001:4860:4860::8888', true], ['64:ff9b::808:808', true],
    ['127.0.0.1', false], ['10.77.0.1', false], ['172.16.0.1', false], ['192.168.1.1', false], ['169.254.169.254', false], ['100.64.0.1', false], ['0.0.0.0', false],
    ['224.0.0.1', false], ['255.255.255.255', false], ['::1', false], ['::', false], ['fd00::1', false], ['fe80::1', false], ['ff02::1', false], ['ff0e::1', false],
    ['::ffff:10.77.0.1', false], ['::ffff:8.8.8.8', false], ['64:ff9b::a4d:1', false], ['2002:7f00:1::1', false], ['ei osoite', false],
]);

it('looks a name up before every try, and turns it down when any of its addresses is private', function () {
    $webhook = webhook('dns.changed');
    $dns = app(DnsLookup::class);
    $dns->onResolver('shop.example.com', 'AAAA', FakeDnsLookup::answer('shop.example.com', ['AAAA' => ['fd00::1']]));
    callApi('POST', '/zones/oma-nimi.com/records', ['name' => 'www', 'type' => 'A', 'value' => '203.0.113.1'])->assertCreated();

    expect(WebhookDelivery::query()->sole()->problem)->toBe(WebhookProblem::NOT_PUBLIC)
        ->and($this->server->sent)->toBe([]);

    app()->instance(DnsLookup::class, new FakeDnsLookup);
    app(Deliveries::class)->resend(WebhookDelivery::query()->sole());
    expect(WebhookDelivery::query()->latest('id')->firstOrFail()->problem)->toBe(WebhookProblem::NO_ADDRESS)
        ->and($webhook->refresh()->failing_since)->not->toBeNull();
});

/**
 * Sends a webhook to a real HTTPS server on this machine.
 *
 * @return array{status: int|string, heard: string}
 */
function sendForReal(string $answer, bool $trusted = true, string $name = 'localhost'): array
{
    $folder = storage_path('framework/testing/webhook-'.uniqid());
    File::ensureDirectoryExists($folder);
    $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
    openssl_x509_export(openssl_csr_sign(openssl_csr_new(['commonName' => $name], $key), null, $key, 2), $certificate);
    openssl_pkey_export($key, $private);
    File::put("{$folder}/server.pem", $private.$certificate);

    $server = new Process([PHP_BINARY, base_path('tests/Support/web-server.php'), "{$folder}/server.pem", "{$folder}/heard", $answer]);
    $server->start();
    $server->waitUntil(fn (string $type, string $said): bool => str_contains($said, "\n"));
    $port = (int) $server->getOutput();

    try {
        // The name leads nowhere: the connection goes to the address that was looked up.
        $status = (new CurlTransport($trusted ? "{$folder}/server.pem" : null))->post("https://localhost:{$port}/hooks", ['127.0.0.1'], ['webhook-id' => 'e1', 'Content-Type' => 'application/json'], '{"päivä":1}');
    } catch (WebhookProblem $problem) {
        $status = $problem->reason;
    } finally {
        $server->stop(0);
        $heard = (string) @file_get_contents("{$folder}/heard");
        File::deleteDirectory($folder);
    }

    return ['status' => $status, 'heard' => $heard];
}

it('speaks to a server over verified TLS, and reads nothing but the status', function () {
    config()->set('northname.webhooks.timeout_seconds', 1);
    $sent = sendForReal('201');

    expect($sent['status'])->toBe(201)
        ->and($sent['heard'])->toStartWith("POST /hooks HTTP/1.1\r\n")->toContain('webhook-id: e1')->toEndWith("\r\n\r\n{\"päivä\":1}")
        ->and(sendForReal('503')['status'])->toBe(503)
        // It isn't followed to where it points.
        ->and(sendForReal('redirect')['status'])->toBe(302)
        ->and(sendForReal('endless')['status'])->toBe(200)
        ->and(sendForReal('slow')['status'])->toBe(WebhookProblem::TIMEOUT)
        ->and(sendForReal('200', trusted: false))->toBe(['status' => WebhookProblem::TLS, 'heard' => ''])
        ->and(sendForReal('200', name: 'muu.example')['status'])->toBe(WebhookProblem::TLS)
        ->and(fn () => (new CurlTransport)->post('https://localhost:1/', ['127.0.0.1'], [], '{}'))->toThrow(WebhookProblem::class, WebhookProblem::NO_CONNECTION);
});

it('is not told of an order twice when a refund is taken back', function () {
    webhook('payment.received', 'order.paid');
    $request = PaymentRequest::create(['account_id' => $this->account->id, 'gateway' => PaymentGateway::BankTransfer, 'status' => 'open', 'amount_cents' => 5000]);
    app(PaymentSettlement::class)->receive($request, 5000, 'PANKKI-2');
    $staff = User::factory()->create(['is_staff' => true]);
    $refund = app(ManualRefunds::class)->byBankTransfer(Payment::query()->sole(), 1000, 'Osa', 'FI2112345600000785', 'Testi Oy', $staff);
    app(ManualRefunds::class)->cancel($refund, $staff, 'Mistake');

    expect($this->server->types())->toBe(['payment.received'])
        ->and(Order::query()->exists())->toBeFalse();
});
