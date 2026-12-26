<?php

use App\Api\Spec\Endpoints;
use App\Billing\Ledger;
use App\Dns\DnsProviders;
use App\Dns\DnsZones;
use App\Dns\Fake\FakeDnsProvider;
use App\Enums\AccountRole;
use App\Enums\ApiScope;
use App\Enums\DomainContactRole;
use App\Enums\LedgerEntryType;
use App\Enums\PriceAction;
use App\Enums\RegistryOperationType;
use App\Enums\RoundingMode;
use App\Health\Dns\DnsLookup;
use App\Health\Dns\FakeDnsLookup;
use App\MailForwarding\EmailForwards;
use App\Models\Account;
use App\Models\Contact;
use App\Models\DnsZone;
use App\Models\Domain;
use App\Models\MailAlias;
use App\Models\MailDestination;
use App\Models\PriceRule;
use App\Models\RegistryOperation;
use App\Models\Tld;
use App\Models\TldCost;
use App\Models\User;
use App\Node\Sleeper;
use App\Registry\Ax\AxWhoisTransport;
use App\Registry\BackendManager;
use App\Registry\Data\ContactData;
use App\Registry\Data\ContactSet;
use App\Registry\Data\Nameserver;
use App\Registry\Fake\FakeBackend;
use App\Settings\SettingsRepository;
use App\Support\Brand;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Process;
use Illuminate\Testing\TestResponse;
use PragmaRX\Google2FA\Google2FA;
use Tests\Support\ApiContract;
use Tests\Support\CallbackSleeper;
use Tests\Support\FakeAxWhois;
use Tests\Support\FakeRdap;
use Tests\Support\RecordingSleeper;
use Tests\Support\SimulatedNodeWorker;
use Tests\Support\TravellingSleeper;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| Feature tests run inside the Laravel application against a fresh database
| (MariaDB northname_test in CI). Unit tests stay plain.
|
*/

pest()->extend(TestCase::class)->use(RefreshDatabase::class)->in('Feature');

/**
 * A verified customer with confirmed (Fortify) two-factor authentication.
 *
 * @param  list<string>  $recoveryCodes
 */
function customerWithTwoFactor(array $recoveryCodes = ['aaaaaaaaaa-bbbbbbbbbb']): User
{
    return User::factory()->create([
        'two_factor_secret' => encrypt(app(Google2FA::class)->generateSecretKey()),
        'two_factor_recovery_codes' => encrypt((string) json_encode($recoveryCodes)),
        'two_factor_confirmed_at' => now(),
    ]);
}

/**
 * The app as somebody else runs it (P75): the configuration read again from another hosts file, with that shop's name,
 * domain and country. Call it before anything the test needs is made.
 */
function asAnotherShop(string $hosts = 'tests/Fixtures/another-shop.conf'): void
{
    $before = $_SERVER['NORTHNAME_HOSTS_FILE'] ?? null;
    $_SERVER['NORTHNAME_HOSTS_FILE'] = $hosts;

    try {
        config(['northname' => require config_path('northname.php')]);
        config(['app.name' => Brand::name()]);
    } finally {
        if ($before === null) {
            unset($_SERVER['NORTHNAME_HOSTS_FILE']);
        } else {
            $_SERVER['NORTHNAME_HOSTS_FILE'] = $before;
        }
    }
}

/**
 * Whether Finnish and Swedish may still be missing: in a pull request from somebody who speaks neither (P73). What is missing
 * is listed then, and the test skipped. No version is made that way.
 */
function translationsMayComeLater(): bool
{
    return getenv('TRANSLATIONS_MAY_COME_LATER') === '1';
}

/**
 * Where a text still names Northname, with a little of what stands around it.
 *
 * @return list<string>
 */
function tracesOfNorthname(string $text): array
{
    preg_match_all('/.{0,60}northname.{0,60}/iu', $text, $found);

    return $found[0];
}

/**
 * The text of a page as a reader sees it, without markup and line breaks.
 */
function readable(string $html): string
{
    // A space before every element, or the last word of one would run into the first of the next.
    $html = str_replace('<', ' <', (string) preg_replace('~<(script|style)[\s\S]*?</\1>~', ' ', $html));

    return trim((string) preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5)));
}

/**
 * .fi, .ax and .com with one-year costs, and (unless $priced is false) an active 25 % markup rule rounded to .99:
 * .fi 15,99 €, .ax 25,99 €, .com 11,99 €.
 */
function storefrontCatalogue(bool $priced = true): void
{
    $costs = ['fi' => 1200, 'ax' => 2000, 'com' => 900];

    foreach ([Tld::factory()->fi()->create(), Tld::factory()->ax()->create(), Tld::factory()->create(['name' => 'com'])] as $tld) {
        foreach ([PriceAction::Register, PriceAction::Renew] as $action) {
            TldCost::factory()->for($tld)->create(['action' => $action, 'years' => 1, 'cost_cents' => $costs[$tld->name]]);
        }
    }

    if ($priced) {
        PriceRule::create([
            'markup_percent_bp' => 2500,
            'markup_fixed_cents' => 0,
            'minimum_margin_cents' => 0,
            'rounding' => RoundingMode::EndsIn99,
            'is_active' => true,
        ]);
    }
}

/**
 * A registrant contact that exists in the database, so registry adapters can create a record for it.
 */
function registrantContacts(): ContactSet
{
    $contact = Contact::factory()->create([
        'first_name' => 'Testi',
        'last_name' => 'Henkilo',
        'phone' => '+358401234567',
        'country_code' => 'FI',
        'city' => 'Helsinki',
        'postal_code' => '00100',
        'address_line1' => 'Esimerkkikatu 1',
    ]);

    return new ContactSet(ContactData::fromContact($contact));
}

/**
 * A simulated EPP worker on node that has just sent a heartbeat. Whenever the server waits for a node job, the worker
 * leases and runs it against $registry over the real signed protocol.
 */
function simulatedNode(?FakeBackend $registry = null, string $environment = 'test'): SimulatedNodeWorker
{
    $worker = new SimulatedNodeWorker(test(), $registry ?? new FakeBackend, $environment);
    $worker->heartbeat()->assertOk();

    app()->instance(Sleeper::class, new CallbackSleeper(function () use ($worker): void {
        $worker->work();
    }));

    // A transfer looks up the domain's nameservers first (P66): never in the real DNS.
    if (! app(DnsLookup::class) instanceof FakeDnsLookup) {
        app()->instance(DnsLookup::class, new FakeDnsLookup);
    }

    return $worker;
}

/**
 * The .ax registry has no API, so the only thing to fake is its whois service. Answers come from the recorded
 * fixtures in tests/Fixtures/ax; a name that isn't listed is free.
 *
 * @param  array<string, string>  $answers  Domain => fixture name
 */
function fakeAxWhois(array $answers = []): FakeAxWhois
{
    $whois = new FakeAxWhois($answers);
    app()->instance(AxWhoisTransport::class, $whois);
    app()->instance(Sleeper::class, new RecordingSleeper);

    return $whois;
}

/**
 * The world as the watch of taken names sees it (P65), at noon on 10 March 2027: the registries' public records, live
 * connections to them, and a clock that jumps where the code would wait.
 */
function watchedWorld(): FakeRdap
{
    test()->travelTo(CarbonImmutable::parse('2027-03-10 12:00:00'));
    app()->instance(Sleeper::class, new TravellingSleeper);

    foreach (['dynadot_sandbox', 'fi_epp_sandbox'] as $sandbox) {
        app(SettingsRepository::class)->set('registries', $sandbox, false, null);
    }

    return FakeRdap::install();
}

/**
 * The code a customer's authenticator app would show right now.
 */
function currentTwoFactorCode(User $user): string
{
    return app(Google2FA::class)->getCurrentOtp(decrypt((string) $user->two_factor_secret));
}

/**
 * A customer in an account with one active domain the fake registry knows, expiring in three months, with its holder
 * (client area, P40). The ending must be in the catalogue (storefrontCatalogue()).
 *
 * @param  array<string, mixed>  $account  Attributes for the account
 * @return array{0: User, 1: Account, 2: Domain}
 */
function clientAreaDomain(FakeBackend $registry, string $name = 'oma-nimi.com', AccountRole $role = AccountRole::Owner, array $account = []): array
{
    $user = User::factory()->create();
    $owner = Account::factory()->create(['name' => 'Oma Oy', ...$account]);
    $owner->users()->attach($user->id, ['role' => $role->value]);
    $expires = now()->addMonths(3)->startOfSecond();

    $domain = Domain::factory()->create([
        'account_id' => $owner->id,
        'tld_id' => Tld::query()->where('name', substr($name, strrpos($name, '.') + 1))->sole()->id,
        'name' => $name,
        'unicode_name' => $name,
        'expires_at' => $expires,
    ]);

    $domain->contacts()->attach(Contact::factory()->for($owner)->create()->id, ['role' => DomainContactRole::Registrant->value]);
    $registry->withDomain($name, CarbonImmutable::instance($expires), 'SALAINEN-KOODI-123');

    return [$user, $owner, $domain];
}

/**
 * The newest registry operation of this kind.
 */
function clientAreaOperation(RegistryOperationType $type): RegistryOperation
{
    return RegistryOperation::query()->where('type', $type->value)->latest('id')->firstOrFail();
}

/**
 * The in-memory DNS provider every zone on Northname DNS is published to in tests (P41).
 */
function fakeDns(): FakeDnsProvider
{
    return app(DnsProviders::class)->fake();
}

/**
 * Gives this installation a service box (P60), or takes it away.
 */
function withServiceBox(bool $there = true): void
{
    foreach (['in_use' => $there, 'addresses' => $there ? ['203.0.113.50'] : [], 'published' => $there ? ['203.0.113.50'] : []] as $key => $value) {
        config()->set("northname.service_box.{$key}", $value);
    }
}

/**
 * An address that is forwarded (P62) to mailboxes whose readers have said yes.
 */
function forwardedAddress(Domain $domain, User $user, string $name = 'info', string $mailboxes = 'anna@example.org'): MailAlias
{
    $alias = app(EmailForwards::class)->set($domain, $user, $name, $mailboxes);
    MailDestination::query()->whereIn('id', $alias->routes()->pluck('mail_destination_id'))->update(['confirmed_at' => now()]);

    return $alias;
}

/**
 * An account the customer API (P74) can work in: a .com domain on our DNS with a company as its holder, €100 of credit, and
 * billing settings, so that orders get invoices. test()->token is its owner's, with every scope.
 */
function apiWorld(AccountRole $role = AccountRole::Owner): void
{
    storefrontCatalogue();
    fakeDns();
    test()->registry = app(BackendManager::class)->fake();

    foreach (['seller_name' => 'Testi Domains', 'seller_address' => "Testikatu 1\n00100 Helsinki", 'seller_email' => 'laskut@example.org'] as $key => $value) {
        app(SettingsRepository::class)->set('billing', $key, $value, null);
    }

    [test()->user, test()->account, test()->domain, test()->zone] = northnameDnsDomain(test()->registry, role: $role);
    test()->holder = test()->domain->contacts()->firstOrFail();
    test()->holder->update([
        'type' => 'organization', 'organization' => 'Testi Oy', 'registration_number' => '2834721-7', 'first_name' => 'Testi', 'phone' => '+358401234567',
        'postal_code' => '00100', 'country_code' => 'FI', 'registry_data' => ['fi_holder_type' => 1], 'is_default' => true,
    ]);
    app(Ledger::class)->credit(test()->account, 10000, LedgerEntryType::Adjustment, 'Test credit');
    test()->token = apiToken(test()->user, test()->account);
}

/**
 * A token of the customer API, with every scope unless told otherwise.
 *
 * @param  list<ApiScope>|null  $scopes
 * @param  array<string, mixed>  $attributes
 */
function apiToken(User $user, Account $account, ?array $scopes = null, array $attributes = []): string
{
    $secret = $user->generateTokenString();
    $token = $user->tokens()->make()->forceFill($attributes + [
        'account_id' => $account->id,
        'name' => 'Testiohjelma',
        'token' => hash('sha256', $secret),
        'abilities' => array_column($scopes ?? ApiScope::cases(), 'value'),
    ]);
    $token->save();

    return $token->id.'|'.$secret;
}

/**
 * Calls the customer API as a program does, with test()->token unless given another, and holds the answer to its description.
 *
 * @param  array<string, mixed>|null  $body
 * @param  array<string, string>  $headers
 */
function callApi(string $method, string $address, ?array $body = null, array $headers = [], ?string $token = null): TestResponse
{
    // Each call is a new program: the guard would remember who made the one before.
    app('auth')->forgetGuards();
    $server = ['HTTP_AUTHORIZATION' => 'Bearer '.($token ?? test()->token), 'CONTENT_TYPE' => 'application/json'];

    foreach ($headers as $name => $value) {
        $server[$name === 'REMOTE_ADDR' ? $name : 'HTTP_'.strtoupper(str_replace('-', '_', $name))] = $value;
    }

    $response = test()->call($method, '/api/v1'.$address, [], [], [], $server, $body === null ? null : (string) json_encode((object) $body));
    ApiContract::check($response, Endpoints::of(app('router')->current()?->getName()));

    return $response;
}

/**
 * What `dig` says ns1 and ns2 serve for a zone's key: the key signing makes for $zone, or nothing at all.
 */
function nameserversServeKeyOf(?string $zone): void
{
    Process::fake(['*' => Process::result($zone === null ? '' : FakeDnsProvider::keyFor($zone)->dnskey->presentation()."\n")]);
}

/**
 * A client-area domain (clientAreaDomain()) that uses Northname DNS: the registry lists ns1 and ns2.northname.example,
 * and its zone has the default records.
 *
 * @return array{0: User, 1: Account, 2: Domain, 3: DnsZone}
 */
function northnameDnsDomain(FakeBackend $registry, string $name = 'oma-nimi.com', AccountRole $role = AccountRole::Owner): array
{
    [$user, $account, $domain] = clientAreaDomain($registry, $name, $role);

    foreach (DnsZones::nameservers() as $index => $host) {
        $domain->nameservers()->create(['hostname' => $host, 'position' => $index + 1]);
    }

    $registry->setNameservers($name, array_map(fn (string $host): Nameserver => new Nameserver($host), DnsZones::nameservers()));
    $zone = app(DnsZones::class)->create($domain, null);

    return [$user, $account, $domain, $zone->refresh()];
}
