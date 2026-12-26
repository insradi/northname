<?php

use App\Enums\DriftField;
use App\Node\Sleeper;
use App\Registry\Data\ContactData;
use App\Registry\Data\ContactSet;
use App\Registry\Data\Nameserver;
use App\Registry\Data\RegisterRequest;
use App\Registry\Data\TransferAway;
use App\Registry\Data\TransferAwayState;
use App\Registry\Data\TransferRequest;
use App\Registry\Data\TransferState;
use App\Registry\Dynadot\DynadotBackend;
use App\Registry\RegistryError;
use App\Registry\RegistryErrorKind;
use App\Settings\SettingsRepository;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Support\RecordingSleeper;

const DYNADOT_KEY = 'SANDBOX-KEY-do-not-log-8f3a91';

/**
 * @return array<string, mixed>
 */
function dynadotFixture(string $name): array
{
    $file = $name === 'tld_price' ? 'tld-price.json' : 'responses.json';
    $data = json_decode((string) file_get_contents(base_path("tests/Fixtures/dynadot/{$file}")), true, flags: JSON_THROW_ON_ERROR);

    return $name === 'tld_price' ? $data : $data[$name];
}

/**
 * Dynadot takes its parameters in the query string, so read them back from the URL.
 *
 * @return array<string, string>
 */
function dynadotQuery(Request $request): array
{
    parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);

    /** @var array<string, string> $query */
    return $query;
}

/**
 * Answers each Dynadot command with a fixture. Later commands may be given a list to answer in order.
 *
 * @param  array<string, string|list<string>>  $byCommand
 */
function fakeDynadot(array $byCommand): void
{
    $remaining = $byCommand;

    Http::fake(function (Request $request) use (&$remaining) {
        $command = dynadotQuery($request)['command'] ?? '';
        $fixture = $remaining[$command] ?? null;

        if (is_array($fixture)) {
            $next = array_shift($remaining[$command]);
            $fixture = is_string($next) ? $next : null;
        }

        return Http::response(dynadotFixture(is_string($fixture) ? $fixture : 'unknown_command'));
    });
}

beforeEach(function () {
    $settings = app(SettingsRepository::class);
    $settings->set('registries', 'dynadot_api_key', DYNADOT_KEY, null, secret: true);
    $settings->set('registries', 'dynadot_sandbox', true, null);

    $this->sleeper = new RecordingSleeper;
    app()->instance(Sleeper::class, $this->sleeper);
});

it('checks availability one name at a time and marks premium names', function () {
    fakeDynadot(['search' => ['search_available', 'search_taken', 'search_premium']]);

    $results = app(DynadotBackend::class)->check(['northname-probe-a9f3.com', 'google.com', 'kahvi.com']);

    expect($results)->toHaveCount(3)
        ->and($results['northname-probe-a9f3.com']->available)->toBeTrue()
        ->and($results['google.com']->available)->toBeFalse()
        ->and($results['kahvi.com']->premium)->toBeTrue();

    Http::assertSentCount(3);
});

it('waits a second between calls, as the regular tier requires', function () {
    fakeDynadot(['search' => ['search_available', 'search_taken']]);

    app(DynadotBackend::class)->check(['a.com', 'b.com']);

    expect($this->sleeper->slept)->toHaveCount(1)
        ->and($this->sleeper->slept[0])->toBeGreaterThan(900)
        ->and($this->sleeper->slept[0])->toBeLessThanOrEqual(1000);
});

it('leaves endings unchecked rather than making the visitor wait', function () {
    config(['northname.dynadot.search_budget_seconds' => 0]);
    fakeDynadot(['search' => 'search_available']);

    $results = app(DynadotBackend::class)->check(['first.com', 'second.com', 'third.com']);

    expect($results)->toHaveCount(1);
    Http::assertSentCount(1);
});

it('reconciles from one listing of the whole account, with nameservers only where Dynadot says, and its renew option', function () {
    fakeDynadot(['list_domain' => 'list_domain_account']);

    $snapshot = app(DynadotBackend::class)->snapshot(['uusinimi.com', 'parkki.com', 'poissa.com'], microtime(true) + 30);
    $ours = $snapshot->found['uusinimi.com'];
    $parked = $snapshot->found['parkki.com'];

    expect(array_keys($snapshot->found))->toBe(['uusinimi.com', 'parkki.com'])
        ->and($snapshot->missing)->toBe(['poissa.com'])
        ->and($snapshot->account)->toBe(['uusinimi.com', 'parkki.com', 'vieras.com'])
        // A list of nameservers, or Dynadot's parking on its own ones: both are known. DS records never are.
        ->and(array_map(fn (Nameserver $nameserver) => $nameserver->hostname, $ours->info->nameservers))->toBe(['ns1.northname.example', 'ns2.northname.example'])
        ->and($ours->reports(DriftField::Nameservers))->toBeTrue()
        ->and($ours->reports(DriftField::Ds))->toBeFalse()
        ->and($ours->autoRenew)->toBeFalse()
        ->and($ours->info->expiresAt?->toDateString())->toBe('2026-09-16')
        // Whether the holder is hidden (P67), only where the listing says.
        ->and($ours->reports(DriftField::Privacy))->toBeTrue()
        ->and($ours->info->hidden)->toBeTrue()
        ->and($parked->reports(DriftField::Privacy))->toBeFalse()
        ->and($parked->info->nameservers)->toBe([])
        ->and($parked->reports(DriftField::Nameservers))->toBeTrue()
        ->and($parked->autoRenew)->toBeTrue();

    // Not asked about, so not in `found`; its "Name Servers" setting without a list would have said nothing anyway.
    Http::assertSentCount(1);
});

it('refuses to reconcile from a listing that stopped before its end, rather than call the rest missing', function () {
    // One domain a page, and every page full: the listing gives up after a hundred pages.
    config(['northname.dynadot.page_size' => 1]);
    fakeDynadot(['list_domain' => 'list_domain']);

    expect(fn () => app(DynadotBackend::class)->snapshot(['uusinimi.com', 'myohemmin.com'], microtime(true) + 30))
        ->toThrow(fn (RegistryError $error) => expect($error->errorCode)->toBe('dynadot_listing_incomplete'));

    Http::assertSentCount(100);
});

it('registers, renews and transfers', function () {
    fakeDynadot([
        'create_contact' => 'create_contact_success',
        'set_ns' => 'set_ns_success',
        'register' => 'register_success',
        'domain_info' => 'domain_info_owned',
        'renew' => 'renew_success',
        'transfer' => 'transfer_order',
    ]);
    $backend = app(DynadotBackend::class);
    $contacts = registrantContacts();

    $registered = $backend->register(new RegisterRequest('uusinimi.com', 2, $contacts, [new Nameserver('ns1.northname.example')]));
    $renewed = $backend->renew('uusinimi.com', 1, CarbonImmutable::create(2026, 9, 16));
    $transfer = $backend->transfer(new TransferRequest('siirto.com', 'Auth-Code-123'));

    expect($registered->domain)->toBe('uusinimi.com')
        ->and($registered->expiresAt?->toDateString())->toBe('2026-09-16')
        // How the new domain is comes from Dynadot, which locks it by itself.
        ->and($registered->transferLocked)->toBeTrue()
        ->and($registered->nameservers)->toHaveCount(2)
        ->and($renewed->expiresAt?->year)->toBe(2027)
        ->and($transfer->state)->toBe(TransferState::Pending)
        ->and($transfer->registryId)->toBe('7781234');

    // The current expiry year is sent with a renewal: Dynadot refuses a repeat, so a domain can't renew twice.
    Http::assertSent(function (Request $request): bool {
        $query = dynadotQuery($request);

        return ($query['command'] ?? '') !== 'renew' || ($query['year'] ?? null) === '2026';
    });
});

it('counts a registration as made even if Dynadot doesn’t say how the domain is afterwards', function () {
    fakeDynadot(['create_contact' => 'create_contact_success', 'register' => 'register_success', 'domain_info' => 'rate_limited']);

    $registered = app(DynadotBackend::class)->register(new RegisterRequest('uusinimi.com', 1, registrantContacts()));

    expect($registered->domain)->toBe('uusinimi.com')
        ->and($registered->expiresAt?->toDateString())->toBe('2026-09-16')
        ->and($registered->hidden)->toBeNull();
});

it('reads domain info, nameservers and the lock', function () {
    fakeDynadot(['domain_info' => 'domain_info_owned']);

    $info = app(DynadotBackend::class)->info('uusinimi.com');

    expect($info->domain)->toBe('uusinimi.com')
        ->and($info->transferLocked)->toBeTrue()
        ->and($info->expiresAt?->toDateString())->toBe('2026-09-16')
        ->and(array_map(fn (Nameserver $ns): string => $ns->hostname, $info->nameservers))->toBe(['ns1.northname.example', 'ns2.northname.example'])
        ->and($info->statuses)->toBe(['active']);
});

it('sets nameservers, locks, fetches an auth code and lists domains', function () {
    fakeDynadot([
        'set_ns' => 'set_ns_success',
        'lock_domain' => 'lock_success',
        'get_transfer_auth_code' => 'auth_code_success',
        'list_domain' => ['list_domain', 'list_domain_empty'],
    ]);
    $backend = app(DynadotBackend::class);

    $backend->setNameservers('uusinimi.com', [new Nameserver('ns1.northname.example'), new Nameserver('ns2.northname.example')]);
    $backend->setLock('uusinimi.com', true);
    $backend->setLock('uusinimi.com', false);

    expect($backend->authCode('uusinimi.com'))->toBe('Xk7-Transfer-Key')
        ->and($backend->listDomains())->toHaveCount(1);

    Http::assertSent(function (Request $request): bool {
        $query = dynadotQuery($request);

        return ($query['command'] ?? '') !== 'set_ns'
            || (($query['ns0'] ?? null) === 'ns1.northname.example' && ($query['ns1'] ?? null) === 'ns2.northname.example');
    });

    // Asking for the code leaves the lock alone; unlocking is asked for in so many words.
    $codes = Http::recorded()->map(fn (array $pair): array => dynadotQuery($pair[0]))->filter(fn (array $query): bool => ($query['command'] ?? '') === 'get_transfer_auth_code');
    expect($codes->map(fn (array $query): ?string => $query['unlock_domain_for_transfer'] ?? null)->values()->all())->toBe(['1', null]);
});

it('hands an unlocking that Dynadot refuses to a person, and finds it done once they have done it', function () {
    fakeDynadot(['get_transfer_auth_code' => 'unlock_refused', 'domain_info' => ['domain_info_owned', 'domain_info_unlocked']]);
    $backend = app(DynadotBackend::class);

    expect(fn () => $backend->setLock('uusinimi.com', false))
        ->toThrow(fn (RegistryError $error) => expect($error->kind)->toBe(RegistryErrorKind::NeedsHuman)
            ->and($error->getMessage())->toContain('Unlock uusinimi.com in Dynadot’s panel'));

    // "Retry now", after somebody unlocked it there: refused again, and all the same it is as it should be.
    $backend->setLock('uusinimi.com', false);
    expect(Http::recorded()->map(fn (array $pair): string => dynadotQuery($pair[0])['command'])->all())
        ->toBe(['get_transfer_auth_code', 'domain_info', 'get_transfer_auth_code', 'domain_info']);
});

it('hides a holder with the privacy service, and shows them only with the consent Dynadot wants (P67)', function () {
    fakeDynadot(['set_privacy' => 'set_privacy_success']);
    $backend = app(DynadotBackend::class);

    $backend->setPrivacy('uusinimi.com', true);
    $backend->setPrivacy('uusinimi.com', false);

    $sent = Http::recorded()->map(fn (array $pair): array => array_diff_key(dynadotQuery($pair[0]), ['key' => true]))->all();

    expect($sent)->toBe([
        ['domain' => 'uusinimi.com', 'option' => 'full', 'whois_privacy_option' => 'yes', 'command' => 'set_privacy'],
        ['domain' => 'uusinimi.com', 'option' => 'off', 'whois_privacy_option' => 'no', 'command' => 'set_privacy'],
    ]);
});

it('says when Dynadot doesn’t take it', function () {
    fakeDynadot(['set_privacy' => 'set_privacy_unsupported']);

    expect(fn () => app(DynadotBackend::class)->setPrivacy('uusinimi.com', true))
        ->toThrow(fn (RegistryError $error) => expect($error->kind)->toBe(RegistryErrorKind::Permanent)->and($error->getMessage())->toContain('unsupported options'));
});

it('reads whether a holder is hidden: only full privacy keeps the name out, and no word is no answer', function (string $fixture, ?bool $hidden) {
    fakeDynadot(['domain_info' => $fixture]);

    expect(app(DynadotBackend::class)->info('uusinimi.com')->hidden)->toBe($hidden);
})->with([
    'full' => ['domain_info_private', true],
    'partial' => ['domain_info_partly_private', false],
    'none' => ['domain_info_owned', false],
    'nothing said' => ['domain_info_silent', null],
]);

it('turns Dynadot errors into the right kind of registry error', function (string $fixture, string $kind, string $code) {
    fakeDynadot(['domain_info' => $fixture, 'register' => $fixture, 'search' => $fixture]);

    expect(fn () => app(DynadotBackend::class)->info('jokin.com'))
        ->toThrow(function (RegistryError $error) use ($kind, $code) {
            expect($error->kind->value)->toBe($kind)
                ->and($error->errorCode)->toBe($code)
                ->and($error->getMessage())->not->toContain(DYNADOT_KEY);
        });
})->with([
    'not in the account' => ['domain_info_not_found', 'permanent', RegistryError::OBJECT_NOT_FOUND],
    'unknown command' => ['unknown_command', 'permanent', 'dynadot_error'],
    'rate limited' => ['rate_limited', 'retryable', RegistryError::RATE_LIMITED],
    'key or IP refused' => ['bad_key', 'needs_human', 'dynadot_access'],
    'no balance' => ['no_balance', 'needs_human', 'dynadot_balance'],
]);

it('retries when Dynadot is unreachable or broken, without leaking the API key', function () {
    Http::fake(fn () => Http::response('gateway timeout', 504));

    expect(fn () => app(DynadotBackend::class)->info('jokin.com'))
        ->toThrow(function (RegistryError $error) {
            expect($error->kind)->toBe(RegistryErrorKind::Retryable)
                ->and($error->errorCode)->toBe(RegistryError::CONNECTION_FAILED)
                ->and($error->getMessage())->not->toContain(DYNADOT_KEY);
        });
});

it('refuses to order for a contact that is no longer in the database', function () {
    fakeDynadot(['register' => 'register_success']);
    $contacts = new ContactSet(new ContactData(
        contactId: 9999, isOrganization: false, name: 'Poistettu', organization: null, registrationNumber: null,
        email: 'poistettu@example.fi', phone: '+358401234567', addressLine1: 'Katu 1', addressLine2: null,
        city: 'Helsinki', postalCode: '00100', state: null, countryCode: 'FI',
    ));

    expect(fn () => app(DynadotBackend::class)->register(new RegisterRequest('uusinimi.com', 1, $contacts)))
        ->toThrow(fn (RegistryError $error) => expect($error->kind)->toBe(RegistryErrorKind::NeedsHuman)
            ->and($error->errorCode)->toBe(RegistryError::MISSING_CONTACT));
});

it('lists the transfers away Dynadot holds, and denies one by its order ID (P49)', function () {
    fakeDynadot([
        'get_transfer_status' => 'transfer_away_mixed',
        'domain_info' => 'domain_info_owned',
        'authorize_transfer_away' => 'authorize_transfer_away_success',
    ]);

    $list = app(DynadotBackend::class)->transfersAway('uusinimi.com');

    expect(array_map(fn (TransferAway $transfer): array => [$transfer->reference, $transfer->state], $list->transfers))->toBe([
        ['9900001', TransferAwayState::Pending],
        ['9900002', TransferAwayState::Closed],
        // A status Dynadot doesn't document still counts as a transfer away that is waiting.
        ['9900003', TransferAwayState::Pending],
    ])->and($list->inAccount)->toBeTrue();

    Http::assertSent(fn (Request $request): bool => (dynadotQuery($request)['command'] ?? '') === 'get_transfer_status'
        && (dynadotQuery($request)['transfer_type'] ?? '') === 'away');

    app(DynadotBackend::class)->denyTransferAway('uusinimi.com', '9900001');

    Http::assertSent(fn (Request $request): bool => (dynadotQuery($request)['command'] ?? '') === 'authorize_transfer_away'
        && (dynadotQuery($request)['order_id'] ?? '') === '9900001'
        && (dynadotQuery($request)['authorize'] ?? '') === 'deny');
});

it('reads no transfer-away order as none, and a domain gone from the account as moved away (P49)', function () {
    fakeDynadot([
        'get_transfer_status' => 'transfer_status_none',
        'domain_info' => ['domain_info_owned', 'domain_info_not_found'],
    ]);

    $still = app(DynadotBackend::class)->transfersAway('uusinimi.com');
    $gone = app(DynadotBackend::class)->transfersAway('uusinimi.com');

    expect($still->transfers)->toBe([])
        ->and($still->inAccount)->toBeTrue()
        ->and($gone->transfers)->toBe([])
        ->and($gone->inAccount)->toBeFalse();
});
