<?php

use App\Enums\DriftField;
use App\Registry\Data\Availability;
use App\Registry\Data\ContactData;
use App\Registry\Data\ContactSet;
use App\Registry\Data\DomainInfo;
use App\Registry\Data\DsData;
use App\Registry\Data\HolderChangeState;
use App\Registry\Data\Nameserver;
use App\Registry\Data\RegisterRequest;
use App\Registry\Fake\FakeBackend;
use App\Registry\Node\FiEppBackend;
use App\Registry\RegistryBackend;
use App\Registry\RegistryError;
use App\Registry\RegistryErrorKind;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/*
 * Behaviour every RegistryBackend must have. Real adapters join the dataset in their own prompts (P21 Dynadot,
 * P24 Traficom EPP), opt-in against their sandboxes, and must provide a name that is already registered elsewhere.
 */
dataset('registry backends', [
    'fake' => fn (): RegistryBackend => (new FakeBackend)->taken('taken-by-someone.test'),
    'fi_epp through a simulated node' => function (): RegistryBackend {
        simulatedNode((new FakeBackend)->taken('taken-by-someone.test'));

        return app(FiEppBackend::class);
    },
]);

function contractDomain(): string
{
    return 'nn-contract-'.Str::lower(Str::random(10)).'.test';
}

function contractContacts(): ContactSet
{
    $person = new ContactData(
        contactId: null,
        isOrganization: false,
        name: 'Testi Henkilö',
        organization: null,
        registrationNumber: null,
        email: 'hostmaster@northname.example',
        phone: '+358.401234567',
        addressLine1: 'Esimerkkikatu 1',
        addressLine2: null,
        city: 'Helsinki',
        postalCode: '00100',
        state: null,
        countryCode: 'FI',
    );

    return new ContactSet($person, $person, $person);
}

it('checks availability in bulk, keyed by domain', function (RegistryBackend $backend) {
    $free = contractDomain();

    $results = $backend->check([$free, 'taken-by-someone.test']);

    expect($results)->toHaveKeys([$free, 'taken-by-someone.test'])
        ->and($results[$free])->toBeInstanceOf(Availability::class)
        ->and($results[$free]->available)->toBeTrue()
        ->and($results['taken-by-someone.test']->available)->toBeFalse();
})->with('registry backends');

it('registers a domain and then reports it in info and listDomains', function (RegistryBackend $backend) {
    $name = contractDomain();

    $registered = $backend->register(new RegisterRequest($name, 2, contractContacts(), [
        new Nameserver('ns1.northname.example'),
        new Nameserver('ns2.northname.example'),
    ]));
    $info = $backend->info($name);

    expect($registered->domain)->toBe($name)
        ->and($info->expiresAt?->toDateString())->toBe(now()->addYears(2)->toDateString())
        ->and(array_map(fn (Nameserver $nameserver) => $nameserver->hostname, $info->nameservers))->toBe(['ns1.northname.example', 'ns2.northname.example'])
        ->and(array_map(fn (DomainInfo $domain) => $domain->domain, $backend->listDomains()))->toContain($name);
})->with('registry backends');

it('refuses to register a taken domain with a permanent error', function (RegistryBackend $backend) {
    expect(fn () => $backend->register(new RegisterRequest('taken-by-someone.test', 1, contractContacts())))
        ->toThrow(function (RegistryError $error) {
            expect($error->kind)->toBe(RegistryErrorKind::Permanent)
                ->and($error->errorCode)->toBe(RegistryError::DOMAIN_NOT_AVAILABLE);
        });
})->with('registry backends');

it('reports a domain outside the account as not found', function (RegistryBackend $backend) {
    expect(fn () => $backend->info(contractDomain()))
        ->toThrow(fn (RegistryError $error) => expect($error->isNotFound())->toBeTrue());
})->with('registry backends');

it('renews from the current expiry date and refuses a stale one', function (RegistryBackend $backend) {
    $name = contractDomain();
    $expiry = $backend->register(new RegisterRequest($name, 1, contractContacts()))->expiresAt;

    expect($expiry)->toBeInstanceOf(CarbonImmutable::class);

    $renewed = $backend->renew($name, 2, $expiry);

    expect($renewed->expiresAt?->toDateString())->toBe($expiry->addYearsNoOverflow(2)->toDateString())
        ->and(fn () => $backend->renew($name, 1, $expiry))
        ->toThrow(fn (RegistryError $error) => expect($error->kind)->toBe(RegistryErrorKind::Permanent));
})->with('registry backends');

it('changes nameservers, lock, DS records and contacts, and returns an auth code', function (RegistryBackend $backend) {
    $name = contractDomain();
    $backend->register(new RegisterRequest($name, 1, contractContacts()));
    $ds = new DsData(12345, 13, 2, str_repeat('AB', 32));

    $backend->setNameservers($name, [new Nameserver('a.example.net'), new Nameserver('b.example.net')]);
    $backend->setLock($name, true);
    $backend->addDs($name, $ds);
    $backend->addDs($name, $ds);
    $backend->setContacts($name, contractContacts());
    $info = $backend->info($name);

    expect(array_map(fn (Nameserver $nameserver) => $nameserver->hostname, $info->nameservers))->toBe(['a.example.net', 'b.example.net'])
        ->and($info->transferLocked)->toBeTrue()
        ->and($info->dsRecords)->toHaveCount(1)
        ->and($info->dsRecords[0]->digest)->toBe(str_repeat('ab', 32));

    $backend->removeDs($name, $ds);
    $backend->removeDs($name, $ds);

    expect($backend->info($name)->dsRecords)->toBe([])
        ->and($backend->authCode($name))->toBeString()->not->toBeEmpty();
})->with('registry backends');

it('gives a domain to another holder, and is not put out by being asked twice', function (RegistryBackend $backend) {
    $name = contractDomain();
    $backend->register(new RegisterRequest($name, 1, contractContacts()));

    expect($backend->changeHolder($name, contractContacts()))->toBe(HolderChangeState::Done)
        ->and($backend->changeHolder($name, contractContacts()))->toBe(HolderChangeState::Done)
        ->and(fn () => $backend->changeHolder(contractDomain(), contractContacts()))
        ->toThrow(fn (RegistryError $error) => expect($error->isNotFound())->toBeTrue());
})->with('registry backends');

it('reports a snapshot of its domains for reconciliation, and says which are not in the account', function (RegistryBackend $backend) {
    $name = contractDomain();
    $elsewhere = contractDomain();
    $backend->register(new RegisterRequest($name, 1, contractContacts(), [new Nameserver('ns1.northname.example'), new Nameserver('ns2.northname.example')]));

    $snapshot = $backend->snapshot([$name, $elsewhere], microtime(true) + 30);

    expect($snapshot->found)->toHaveKey($name)
        ->and($snapshot->found[$name]->info->expiresAt?->toDateString())->toBe(now()->addYear()->toDateString())
        ->and($snapshot->found[$name]->reports(DriftField::Expiry))->toBeTrue()
        ->and(array_map(fn (Nameserver $nameserver) => $nameserver->hostname, $snapshot->found[$name]->info->nameservers))->toBe(['ns1.northname.example', 'ns2.northname.example'])
        ->and($snapshot->missing)->toBe([$elsewhere])
        ->and($snapshot->unreadable)->toBe([])
        ->and($snapshot->unreached)->toBe([]);
})->with('registry backends');

it('asks about one domain even when its time is up, and leaves the rest for the next job', function (RegistryBackend $backend) {
    $first = contractDomain();
    $second = contractDomain();

    $snapshot = $backend->snapshot([$first, $second], microtime(true) - 1);

    expect($snapshot->missing)->toBe([$first])
        ->and($snapshot->unreached)->toBe([$second]);
})->with('registry backends');
