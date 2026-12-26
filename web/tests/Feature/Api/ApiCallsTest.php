<?php

use App\Enums\AccountRole;
use App\Enums\ApiErrorCode;
use App\Enums\ApiScope;
use App\Http\Middleware\Api\StartApiCall;
use App\Models\Account;
use App\Models\ApiIdempotencyKey;
use App\Models\ApiToken;
use App\Models\AuditLog;
use App\Models\Contact;
use App\Models\DnsRecord;
use App\Models\Domain;
use App\Models\Order;
use App\Models\User;
use App\Notifications\SecurityAlert;
use App\Security\SecurityAlerts;
use App\Settings\MissingSettingException;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Route;

/*
 * P74: what every call to the customer API has in common: who may make it, how often, what a refusal looks like, and that the
 * same thing sent twice is done once.
 */

beforeEach(function () {
    Notification::fake();
    apiWorld();
});

it('works in the token’s account only, and shows nothing of any other', function () {
    [, , $theirs] = clientAreaDomain($this->registry, 'muiden.com');

    expect(callApi('GET', '/account')->json('data'))->toMatchArray(['name' => 'Oma Oy', 'role' => 'owner', 'frozen' => false])
        ->and(callApi('GET', '/domains')->json('data.*.name'))->toBe(['oma-nimi.com']);

    callApi('GET', "/domains/{$theirs->name}")->assertNotFound();
    callApi('PUT', "/domains/{$theirs->name}/lock", ['locked' => false])->assertNotFound();
    callApi('GET', '/contacts/'.$theirs->contacts()->sole()->id)->assertNotFound();
    callApi('GET', "/zones/{$theirs->name}/records")->assertNotFound();
    callApi('POST', '/zones', ['domain' => $theirs->name])->assertUnprocessable();
});

it('lets a token do no more than whoever made it, and nothing once they have left', function () {
    $technical = User::factory()->create();
    $this->account->users()->attach($technical->id, ['role' => AccountRole::Technical->value]);
    $token = apiToken($technical, $this->account);
    $terms = ['accept' => ['our_terms', 'start_now'], 'total_cents' => 1199];

    callApi('PUT', '/domains/oma-nimi.com/lock', ['locked' => false], token: $token)->assertAccepted();

    foreach ([
        ['PUT', '/domains/oma-nimi.com/auto-renew', ['auto_renew' => false], []],
        ['POST', '/orders/renew', ['domains' => ['oma-nimi.com']] + $terms, ['Idempotency-Key' => 'a']],
        ['PATCH', "/contacts/{$this->holder->id}", ['city' => 'Turku'], []],
    ] as [$method, $address, $body, $headers]) {
        expect(callApi($method, $address, $body, $headers, $token)->assertForbidden()->json('error.code'))->toBe('role_forbidden');
    }

    // Now they look after the money instead.
    $this->account->users()->updateExistingPivot($technical->id, ['role' => AccountRole::Billing->value]);
    callApi('PUT', '/domains/oma-nimi.com/auto-renew', ['auto_renew' => false], token: $token)->assertOk();
    expect(callApi('POST', '/zones/oma-nimi.com/records', ['name' => 'a', 'type' => 'A', 'value' => '203.0.113.1'], token: $token)->json('error.code'))->toBe('role_forbidden');

    $this->account->users()->detach($technical->id);
    expect(ApiToken::query()->where('tokenable_id', $technical->id)->exists())->toBeFalse()
        ->and(callApi('GET', '/account', token: $token)->json('error.code'))->toBe('unauthenticated');
});

it('turns away a token that has ended, one that was revoked, and one whose account or owner is gone', function (Closure $end) {
    callApi('GET', '/account')->assertOk();
    $end();

    callApi('GET', '/account')->assertUnauthorized()->assertHeader('WWW-Authenticate', 'Bearer');
})->with([
    'ended' => fn () => ApiToken::query()->sole()->forceFill(['expires_at' => now()->subMinute()])->save(),
    'revoked' => fn () => ApiToken::query()->sole()->delete(),
    'account closed' => fn () => test()->account->update(['closed_at' => now()]),
    'owner closed' => fn () => test()->user->forceFill(['closed_at' => now()])->save(),
    'owner is staff' => fn () => test()->user->forceFill(['is_staff' => true])->save(),
]);

it('doesn’t take somebody who is signed in on the website for a token', function () {
    $this->actingAs($this->user);

    $this->getJson('/api/v1/account')->assertUnauthorized()->assertJsonPath('error.code', 'unauthenticated');
});

it('makes an address with wrong tokens wait, and nobody else', function () {
    config()->set('northname.api.wrong_tokens_per_minute', 2);

    foreach ([401, 401, 429] as $status) {
        callApi('GET', '/account', headers: ['REMOTE_ADDR' => '198.51.100.9'], token: '99|api_arvaus')->assertStatus($status);
    }

    // Not even with a good one, until the minute is over.
    callApi('GET', '/account', headers: ['REMOTE_ADDR' => '198.51.100.9'])->assertStatus(429)->assertHeader('Retry-After');
    callApi('GET', '/account')->assertOk();
    $this->travel(61)->seconds();
    callApi('GET', '/account', headers: ['REMOTE_ADDR' => '198.51.100.9'])->assertOk();
});

it('works only from the addresses a token was given', function () {
    $token = apiToken($this->user, $this->account, attributes: ['allowed_ips' => ['203.0.113.0/24', '2001:db8:1::/48']]);

    foreach (['203.0.113.7' => 200, '2001:db8:1:2::3' => 200, '203.0.114.7' => 403, '2001:db8:2::3' => 403] as $address => $status) {
        callApi('GET', '/account', headers: ['REMOTE_ADDR' => $address], token: $token)->assertStatus($status);
    }

    expect(callApi('GET', '/account', headers: ['REMOTE_ADDR' => '198.51.100.1'], token: $token)->json('error'))
        ->toMatchArray(['code' => 'address_not_allowed', 'message' => 'This token doesn’t work from 198.51.100.1.']);
    // They were named in advance, so nobody is told about them.
    Notification::assertNothingSent();
    expect(AuditLog::query()->where('event', 'api_token.new_address')->count())->toBe(2);
});

it('tells the owners when a token is used from somewhere new, once for each place and not without end', function () {
    config()->set('northname.api.address_alerts_per_day', 2);
    $colleague = User::factory()->create();
    $this->account->users()->attach($colleague->id, ['role' => AccountRole::Technical->value]);
    $token = apiToken($colleague, $this->account);
    $from = fn (string $address) => callApi('GET', '/account', headers: ['REMOTE_ADDR' => $address], token: $token)->assertOk();

    $from('198.51.100.1');
    $from('198.51.100.1');
    Notification::assertSentToTimes($this->user, SecurityAlert::class, 1);
    // Whoever made it hears of it as well.
    Notification::assertSentTo($colleague, fn (SecurityAlert $alert): bool => $alert->kind === SecurityAlerts::API_TOKEN_NEW_ADDRESS
        && $alert->details['ip'] === '198.51.100.1' && $alert->details['of'] === $colleague->name);

    // An IPv6 address changes its last half by itself: the same network is the same place.
    $from('2001:db8:5:6:1111:2222:3333:4444');
    $from('2001:db8:5:6:5555:6666:7777:8888');
    Notification::assertSentToTimes($this->user, SecurityAlert::class, 2);

    // Enough for today. The log has them all.
    $from('198.51.100.3');
    Notification::assertSentToTimes($this->user, SecurityAlert::class, 2);
    expect(AuditLog::query()->where('event', 'api_token.new_address')->count())->toBe(3);

    $used = ApiToken::query()->where('tokenable_id', $colleague->id)->sole();
    expect(array_column($used->addresses, 'address'))->toBe(['198.51.100.3', '2001:db8:5:6::/64', '198.51.100.1'])
        ->and($used->last_used_ip)->toBe('198.51.100.3')
        ->and($used->last_used_at)->not->toBeNull();
});

it('limits a token, an account, and what costs more, and says how much is left', function () {
    config()->set('northname.api.calls_per_token', 3);
    config()->set('northname.api.calls_per_account', 5);

    $first = callApi('GET', '/account')->assertOk();
    expect([$first->headers->get('RateLimit-Limit'), $first->headers->get('RateLimit-Remaining')])->toBe(['3', '2'])
        ->and((int) $first->headers->get('RateLimit-Reset'))->toBeBetween(1, 60);

    callApi('GET', '/account')->assertOk();
    callApi('GET', '/account')->assertOk();
    $over = callApi('GET', '/account')->assertStatus(429);
    expect($over->json('error.code'))->toBe('rate_limited')
        ->and($over->headers->get('RateLimit-Remaining'))->toBe('0')
        ->and((int) $over->headers->get('Retry-After'))->toBeBetween(1, 60);

    // Another token has calls of its own, until the account has none.
    $other = apiToken($this->user, $this->account);
    expect(callApi('GET', '/account', token: $other)->assertOk()->headers->get('RateLimit-Limit'))->toBe('5');
    callApi('GET', '/account', token: $other)->assertOk();
    callApi('GET', '/account', token: $other)->assertStatus(429);

    $this->travel(61)->seconds();
    callApi('GET', '/account')->assertOk();

    // Checking names has the budget of the search in the shop, whichever token asks.
    config()->set(['northname.api.calls_per_token' => 100, 'northname.api.calls_per_account' => 100, 'northname.storefront.searches_per_minute' => 1]);
    callApi('GET', '/availability?domains=uusi.com')->assertOk();
    callApi('GET', '/availability?domains=uusi.com', token: $other)->assertStatus(429);
    callApi('GET', '/account')->assertOk();
});

it('says what is wrong with each field, and takes none it doesn’t know', function () {
    $wrong = fn (string $method, string $address, ?array $body = null) => callApi($method, $address, $body)->assertUnprocessable()->json('error.fields');

    expect($wrong('PUT', '/domains/oma-nimi.com/nameservers', ['nameserver' => []]))->toBe(['nameservers' => ['This is needed.'], 'nameserver' => ['There is no such field here.']])
        ->and($wrong('PUT', '/domains/oma-nimi.com/nameservers', ['nameservers' => [['host' => 5], ['hosts' => 'x']]]))->toBe([
            'nameservers.0.host' => ['It has to be text.'],
            'nameservers.1.host' => ['This is needed.'],
            'nameservers.1.hosts' => ['There is no such field here.'],
        ])
        // What the client area would say about them comes from the client area.
        ->and($wrong('PUT', '/domains/oma-nimi.com/nameservers', ['nameservers' => [['host' => 'ns1.oma-nimi.com'], ['host' => 'ns2.muualla.net']]]))
        ->toBe(['nameservers' => ['ns1.oma-nimi.com is inside oma-nimi.com, so write its IP address after the name.']])
        ->and($wrong('PUT', '/domains/oma-nimi.com/lock', ['locked' => 'yes']))->toBe(['locked' => ['It has to be true or false.']])
        ->and($wrong('GET', '/domains?limit=1000'))->toBe(['limit' => ['It can be at most 100.']])
        ->and($wrong('GET', '/domains?limit=paljon'))->toBe(['limit' => ['It has to be a whole number.']])
        ->and($wrong('GET', '/domains?stauts=expired'))->toBe(['stauts' => ['There is no such field here.']])
        ->and($wrong('GET', '/domains?status=old')['status'][0])->toStartWith('It has to be one of: pending_payment, ')
        ->and($wrong('GET', '/domains?expires_before=huomenna'))->toBe(['expires_before' => ['It has to be a date, such as 1990-05-17.']])
        ->and($wrong('GET', '/availability'))->toBe(['domains' => ['This is needed.']]);
});

it('refuses a body that isn’t a JSON object, and parameters that aren’t text', function () {
    $send = function (string $address, string $method, ?string $body): string {
        app('auth')->forgetGuards();

        return (string) $this->call($method, $address, [], [], [], ['HTTP_AUTHORIZATION' => "Bearer {$this->token}"], $body)->json('error.code');
    };

    foreach (['locked=true', '[true]', '"locked"', '{"locked":tru', "{\"locked\":\"\xff\"}"] as $body) {
        expect($send('/api/v1/domains/oma-nimi.com/lock', 'PUT', $body))->toBe('invalid_json', $body);
    }

    expect($send('/api/v1/domains?search=%ff', 'GET', null))->toBe('validation_failed');
});

it('has one shape for every refusal, also where no endpoint is', function () {
    $refusal = fn (string $method, string $address) => $this->json($method, $address)->assertHeader('X-Request-Id');

    expect($refusal('GET', '/api/v1/nothing')->assertNotFound()->json('error'))->toMatchArray(['code' => 'not_found', 'fields' => null, 'details' => null])
        ->and($refusal('DELETE', '/api/v1/domains')->assertStatus(405)->json('error.code'))->toBe('method_not_allowed')
        ->and($refusal('GET', '/api/v2/domains')->assertNotFound()->json('error.code'))->toBe('not_found');
});

it('keeps what broke to itself, and gives the call’s ID to ask by', function () {
    Route::middleware('api-test')->get('/api/v1/rikki', fn () => throw new RuntimeException('SQLSTATE: salainen'));
    Route::get('/api/v1/puuttuu', fn () => throw MissingSettingException::for('Registries', 'Dynadot API key'));
    Route::aliasMiddleware('api-test', StartApiCall::class);

    $broken = $this->getJson('/api/v1/rikki')->assertStatus(500);
    expect($broken->getContent())->not->toContain('salainen')
        ->and($broken->json('error.code'))->toBe('server_error')
        ->and($broken->json('error.request_id'))->toBe($broken->headers->get('X-Request-Id'));

    expect($this->getJson('/api/v1/puuttuu')->assertStatus(503)->json('error'))->toMatchArray(['code' => 'unavailable', 'message' => ApiErrorCode::Unavailable->meaning()]);
});

it('pages through a list without losing or repeating anything, whatever comes meanwhile', function () {
    foreach (range(1, 6) as $number) {
        Domain::factory()->for($this->account)->for($this->domain->tld)->create(['name' => "b{$number}.com", 'unicode_name' => "b{$number}.com"]);
    }

    $first = callApi('GET', '/domains?limit=3');
    expect($first->json('data.*.name'))->toBe(['b1.com', 'b2.com', 'b3.com']);

    // One that comes before the cursor doesn't push another onto the next page.
    Domain::factory()->for($this->account)->for($this->domain->tld)->create(['name' => 'a-uusi.com', 'unicode_name' => 'a-uusi.com']);
    $second = callApi('GET', '/domains?limit=3&cursor='.$first->json('next_cursor'));
    $third = callApi('GET', '/domains?limit=3&cursor='.$second->json('next_cursor'));

    expect($second->json('data.*.name'))->toBe(['b4.com', 'b5.com', 'b6.com'])
        ->and($third->json('data.*.name'))->toBe(['oma-nimi.com'])
        ->and($third->json('next_cursor'))->toBeNull();

    // Records are in an order of three columns, one of them an enum.
    $names = [];
    $cursor = '';

    do {
        $page = callApi('GET', '/zones/oma-nimi.com/records?limit=1'.$cursor);
        $names[] = $page->json('data.0.name').' '.$page->json('data.0.type');
        $cursor = '&cursor='.$page->json('next_cursor');
    } while ($page->json('next_cursor') !== null);

    expect($names)->toBe(['_dmarc TXT', '@ MX', '@ TXT']);

    foreach (['roskaa', base64_encode('{"id":1}'), base64_encode('{"name":{"a":1},"_pointsToNextItems":true}'), base64_encode('{"muu":1,"_pointsToNextItems":true}')] as $made) {
        callApi('GET', '/domains?cursor='.rawurlencode($made))->assertUnprocessable()->assertJsonPath('error.fields.cursor.0', 'This isn’t a cursor of this list. Leave it out to start from the beginning.');
    }
});

it('does a repeated write once, and gives the first answer again', function () {
    $record = ['name' => 'www', 'type' => 'A', 'value' => '203.0.113.10'];
    $add = fn (string $key, array $body) => callApi('POST', '/zones/oma-nimi.com/records', $body, ['Idempotency-Key' => $key]);

    $first = $add('avain-1', $record)->assertCreated();
    $again = $add('avain-1', $record)->assertCreated()->assertHeader('Idempotency-Replayed', 'true');

    expect($again->getContent())->toBe($first->getContent())
        ->and($first->headers->has('Idempotency-Replayed'))->toBeFalse()
        ->and(DnsRecord::query()->where('name', 'www')->count())->toBe(1);

    // The same key for something else is a mistake, whatever the difference.
    expect($add('avain-1', ['value' => '203.0.113.11'] + $record)->assertUnprocessable()->json('error.code'))->toBe('idempotency_key_reused');
    expect(callApi('POST', '/zones', ['domain' => 'oma-nimi.com'], ['Idempotency-Key' => 'avain-1'])->json('error.code'))->toBe('idempotency_key_reused');

    // Capital letters make another key, and another account's keys are its own.
    $add('AVAIN-1', ['name' => 'www2'] + $record)->assertCreated();
    [$user, $account] = clientAreaDomain($this->registry, 'toinen.com');
    callApi('POST', '/contacts', ['type' => 'person', 'first_name' => 'A', 'last_name' => 'B', 'email' => 'a@example.org', 'phone' => '+358401234567', 'address_line1' => 'Katu 1', 'postal_code' => '00100', 'city' => 'Turku', 'country_code' => 'FI'], ['Idempotency-Key' => 'avain-1'], apiToken($user, $account))->assertCreated();

    // What is kept can't be read in the database, and is over in a day.
    expect(ApiIdempotencyKey::query()->firstOrFail()->getRawOriginal('answer'))->not->toContain('203.0.113.10');
    $this->travel(25)->hours();
    $add('avain-1', ['name' => 'www3'] + $record)->assertCreated()->assertHeaderMissing('Idempotency-Replayed');
});

it('doesn’t hold a refusal against a key, but never runs a call again that broke off', function () {
    $record = ['name' => 'www', 'type' => 'A', 'value' => '203.0.113.10'];
    $key = ['Idempotency-Key' => 'avain-2'];

    callApi('POST', '/zones/oma-nimi.com/records', ['value' => 'ei osoite'] + $record, $key)->assertUnprocessable();
    callApi('POST', '/zones/oma-nimi.com/records', $record, $key)->assertCreated();

    // One that is still at it, and then one nobody will ever hear from again.
    ApiIdempotencyKey::query()->update(['status' => null, 'answer' => null]);
    expect(callApi('POST', '/zones/oma-nimi.com/records', $record, $key)->assertConflict()->assertHeader('Retry-After')->json('error.code'))->toBe('idempotency_in_progress');
    $this->travel(3)->minutes();
    expect(callApi('POST', '/zones/oma-nimi.com/records', $record, $key)->assertConflict()->json('error.code'))->toBe('idempotency_unfinished')
        ->and(DnsRecord::query()->where('name', 'www')->count())->toBe(1);

    expect(callApi('POST', '/zones/oma-nimi.com/records', $record, ['Idempotency-Key' => 'väli lyönti'])->assertUnprocessable()->json('error.fields'))->toHaveKey('Idempotency-Key');
});

it('places one order of an account at a time', function () {
    $order = ['domains' => ['oma-nimi.com'], 'total_cents' => 1199, 'accept' => ['our_terms', 'start_now']];
    $other = Cache::lock("api:ordering:{$this->account->id}", 60);
    expect($other->get())->toBeTrue();

    $refused = callApi('POST', '/orders/renew', $order, ['Idempotency-Key' => 'tilaus-1'])->assertStatus(429)->assertHeader('Retry-After', '5');
    expect($refused->json('error.code'))->toBe('rate_limited')
        ->and($refused->json('error.message'))->toStartWith('Another order of this account is being placed.')
        ->and($this->account->orders()->exists())->toBeFalse();

    // Everything else goes on meanwhile, and the same call goes through once the other one is done, whatever became of it.
    callApi('GET', '/domains')->assertOk();
    $other->release();
    callApi('POST', '/orders/renew', ['total_cents' => 1] + $order, ['Idempotency-Key' => 'tilaus-1'])->assertConflict();
    callApi('POST', '/orders/renew', $order, ['Idempotency-Key' => 'tilaus-1'])->assertCreated();
});

it('takes no order without a key', function () {
    $order = ['domains' => ['oma-nimi.com'], 'accept' => ['our_terms', 'start_now'], 'total_cents' => 1199];

    expect(callApi('POST', '/orders/renew', $order)->assertStatus(400)->json('error.code'))->toBe('idempotency_key_required')
        ->and(Order::query()->exists())->toBeFalse();
});

it('writes the token’s name beside what it did', function () {
    callApi('PUT', '/domains/oma-nimi.com/auto-renew', ['auto_renew' => false])->assertOk();

    expect(AuditLog::query()->where('event', 'domain.auto_renew_changed')->sole())
        ->user_id->toBe($this->user->id)
        ->context->toMatchArray(['domain' => 'oma-nimi.com', 'auto_renew' => false, 'api_token' => 'Testiohjelma']);
});

it('has the scopes a token was given in advance, and no more', function () {
    $token = apiToken($this->user, $this->account, [ApiScope::DomainsRead], ['expires_at' => CarbonImmutable::parse('2036-05-01 21:59:59')]);

    expect(callApi('GET', '/account', token: $token)->json('data.token'))->toBe([
        'name' => 'Testiohjelma', 'scopes' => ['domains:read'], 'expires_at' => '2036-05-01T21:59:59Z', 'allowed_addresses' => null,
    ]);
});

it('never shows a holder’s identity data, only that it is there', function () {
    $holder = Contact::factory()->for($this->account)->create(['registry_data' => ['fi_identity' => '131052-308T']]);
    $answer = callApi('GET', "/contacts/{$holder->id}");

    expect($answer->json('data.identity_on_file'))->toBeTrue()
        ->and($answer->getContent())->not->toContain('308T');
});

it('still works in an account with several members’ tokens after one of them closes theirs', function () {
    $second = User::factory()->create();
    $other = Account::factory()->create();
    $this->account->users()->attach($second->id, ['role' => AccountRole::Owner->value]);
    $other->users()->attach($second->id, ['role' => AccountRole::Owner->value]);
    $here = apiToken($second, $this->account);
    $there = apiToken($second, $other);

    $this->account->users()->detach($second->id);

    callApi('GET', '/account', token: $here)->assertUnauthorized();
    callApi('GET', '/account', token: $there)->assertOk();
    callApi('GET', '/account')->assertOk();
});
