<?php

use Northname\EppWorker\Epp\Commands\Domains;
use Tests\Support\FakeClock;
use Tests\Support\FakeNodeApi;
use Tests\Support\MockEppServer;

/*
 * Every .fi command against the mock registry, which behaves like Traficom's test registry did on 2026-09-16.
 * Job payloads are checked against /protocol before they are queued, and results after they are reported.
 */

beforeEach(function () {
    $this->api = new FakeNodeApi(TEST_NODE_SECRET);
    $this->clock = new FakeClock;
    $this->log = fopen('php://memory', 'w+');
    $this->config = workerConfig();
    $this->worker = testWorker($this->api, $this->config, $this->clock, $this->log);
    $this->epp = new MockEppServer(['taken' => 'varattu.fi', 'foreign' => 'siirto.fi:Oikea-Avain-2026!']);
    $this->api->epp = mockEppSettings($this->epp->port);
    sendPassword($this);
});

/**
 * @param  array<string, mixed>  $registrant
 * @param  list<array{hostname: string, addresses: list<string>}>  $nameservers
 * @return array<string, mixed>|null
 */
function register(object $test, string $domain, array $registrant, array $nameservers = [], int $years = 1): ?array
{
    return runJob($test, 'domain.create', ['domain' => $domain, 'years' => $years, 'contacts' => contactSet($registrant), 'nameservers' => $nameservers]);
}

function ns(string $hostname, string ...$addresses): array
{
    return ['hostname' => $hostname, 'addresses' => array_values($addresses)];
}

it('registers a domain: creates the registrant record, then the domain with its nameservers', function () {
    $result = register($this, 'uusi.fi', fiCompany(), [ns('ns1.northname.example'), ns('ns2.northname.example')], years: 2);
    $state = $this->epp->state();

    expect($result['status'])->toBe('succeeded')
        ->and($result['result'])->toMatchArray([
            'domain' => 'uusi.fi',
            'transfer_locked' => true,
            'contact_handles' => [['contact_id' => 42, 'handle' => 'C5195177']],
        ])
        ->and($result['result']['expires_at'])->toBe('2028-09-16T16:51:31+00:00')
        ->and($state['domains']['uusi.fi'])->toMatchArray(['registrant' => 'C5195177', 'ns' => ['ns1.northname.example', 'ns2.northname.example']])
        ->and($state['contacts']['C5195177'])->toMatchArray(['type' => '1', 'register' => '2834721-7'])
        ->and($this->epp->events('domain_create')[0])->toMatchArray(['years' => 2, 'registrant' => 'C5195177']);
});

it('registers a Finnish person with the identity code, and never logs it', function () {
    $result = register($this, 'henkilo.fi', fiPerson());

    expect($result['status'])->toBe('succeeded')
        ->and($this->epp->events('contact_create')[0])->toMatchArray(['type' => '0', 'finnish' => true, 'refused' => null])
        ->and(logText($this->log))->not->toContain('031294-311W');
});

it('reuses the registrant record for the next domain, and updates it only when the contact changed', function () {
    register($this, 'eka.fi', fiCompany());
    register($this, 'toka.fi', fiCompany());

    expect($this->epp->events('contact_create'))->toHaveCount(1)
        ->and($this->epp->events('contact_update'))->toBe([]);

    $moved = fiCompany(overrides: ['address' => ['line1' => 'Uusikatu 5', 'line2' => null, 'city' => 'Espoo', 'postal_code' => '02100', 'state' => null, 'country_code' => 'FI']]);
    $result = register($this, 'kolmas.fi', $moved);

    expect($this->epp->events('contact_create'))->toHaveCount(1)
        ->and($this->epp->events('contact_update'))->toHaveCount(1)
        ->and($this->epp->state()['contacts']['C5195177']['street'])->toBe('Uusikatu 5')
        ->and($this->epp->state()['domains']['kolmas.fi']['registrant'])->toBe('C5195177')
        ->and($result['result']['contact_handles'])->toBe([['contact_id' => 42, 'handle' => 'C5195177']]);
});

it("uses server's registry ID when its own record of the contact is gone", function () {
    register($this, 'eka.fi', fiCompany());

    // A fresh state directory: as after reinstalling node.
    $this->config = workerConfig();
    $this->worker = testWorker($this->api, $this->config, $this->clock, $this->log);
    sendPassword($this);

    register($this, 'toka.fi', fiCompany(overrides: ['registry_handle' => 'C5195177']));

    expect($this->epp->events('contact_create'))->toHaveCount(1)
        ->and($this->epp->events('contact_update'))->toHaveCount(1)
        ->and($this->epp->state()['domains']['toka.fi']['registrant'])->toBe('C5195177');
});

it('stops an incomplete contact before anything reaches Traficom, naming what is missing but not the data', function (array $contact, string $missing) {
    $result = register($this, 'kesken.fi', $contact);

    expect($result['error'])->toMatchArray(['kind' => 'needs_human', 'code' => 'contact_incomplete'])
        ->and($result['error']['message'])->toContain($missing)
        ->and($this->epp->events('contact_create'))->toBe([])
        ->and($this->epp->events('domain_create'))->toBe([]);
})->with([
    'Finnish person without identity code' => [fiPerson(overrides: ['registry_data' => new stdClass]), 'personal identity code'],
    'foreign person without birth date' => [fiPerson(overrides: ['registry_data' => new stdClass, 'address' => ['line1' => 'Testgatan 3', 'line2' => null, 'city' => 'Stockholm', 'postal_code' => '11122', 'state' => null, 'country_code' => 'SE']]), 'birth date'],
    'company without business ID' => [fiCompany(overrides: ['registration_number' => null]), 'register number'],
    'Finnish postcode that is not five digits' => [fiCompany(overrides: ['address' => ['line1' => 'Testikatu 1', 'line2' => null, 'city' => 'Helsinki', 'postal_code' => '100', 'state' => null, 'country_code' => 'FI']]), 'five-digit'],
]);

it('reports a name that is already taken as not available', function () {
    $result = register($this, 'varattu.fi', fiCompany());

    expect($result['error'])->toMatchArray(['kind' => 'permanent', 'code' => 'domain_not_available']);
});

it('reads a domain of this account, and treats anyone else\'s as not found', function () {
    register($this, 'oma.fi', fiCompany(), [ns('ns1.northname.example')]);

    $ours = runJob($this, 'domain.info', ['domain' => 'oma.fi']);
    $foreign = runJob($this, 'domain.info', ['domain' => 'varattu.fi']);
    $missing = runJob($this, 'domain.info', ['domain' => 'eiole.fi']);

    expect($ours['result'])->toMatchArray([
        'domain' => 'oma.fi',
        'expires_at' => '2027-09-16T16:51:31+00:00',
        'created_at' => '2026-09-16T16:51:31+00:00',
        'nameservers' => [['hostname' => 'ns1.northname.example', 'addresses' => []]],
        'transfer_locked' => true,
        'ds_records' => [],
        'statuses' => ['Granted'],
    ])
        ->and($foreign['error'])->toMatchArray(['kind' => 'permanent', 'code' => 'object_not_found'])
        ->and($missing['error'])->toMatchArray(['kind' => 'permanent', 'code' => 'object_not_found']);
});

it('renews from the current expiry date, and refuses a stale one instead of renewing twice', function () {
    register($this, 'uusittava.fi', fiCompany());

    $renewed = runJob($this, 'domain.renew', ['domain' => 'uusittava.fi', 'years' => 3, 'current_expiry' => '2027-09-16']);
    $again = runJob($this, 'domain.renew', ['domain' => 'uusittava.fi', 'years' => 3, 'current_expiry' => '2027-09-16']);

    expect($renewed['result']['expires_at'])->toBe('2030-09-16T16:51:31+00:00')
        ->and($again['error'])->toMatchArray(['kind' => 'needs_human', 'code' => 'expiry_mismatch'])
        ->and($this->epp->events('domain_renew'))->toHaveCount(2);
});

it('changes nameservers in one update, with glue for a nameserver inside the domain', function () {
    register($this, 'nimipalvelin.fi', fiCompany(), [ns('ns1.northname.example'), ns('ns2.northname.example')]);

    $noGlue = runJob($this, 'domain.update_nameservers', ['domain' => 'nimipalvelin.fi', 'nameservers' => [ns('ns1.northname.example'), ns('ns1.nimipalvelin.fi')]]);
    $withGlue = runJob($this, 'domain.update_nameservers', ['domain' => 'nimipalvelin.fi', 'nameservers' => [ns('ns1.northname.example'), ns('ns1.nimipalvelin.fi', '192.0.2.10', '2001:db8::10')]]);
    $sameAgain = runJob($this, 'domain.update_nameservers', ['domain' => 'nimipalvelin.fi', 'nameservers' => [ns('ns1.northname.example'), ns('ns1.nimipalvelin.fi', '192.0.2.10', '2001:db8::10')]]);
    $newGlue = runJob($this, 'domain.update_nameservers', ['domain' => 'nimipalvelin.fi', 'nameservers' => [ns('ns1.northname.example'), ns('ns1.nimipalvelin.fi', '192.0.2.20')]]);

    $state = $this->epp->state();
    $updates = array_filter($this->epp->events('domain_update'), fn (array $event): bool => $event['kinds'] === ['nameservers']);

    expect($noGlue['error'])->toMatchArray(['kind' => 'needs_human', 'code' => 'glue_required'])
        ->and($withGlue['status'])->toBe('succeeded')
        ->and($sameAgain['status'])->toBe('succeeded')
        ->and($newGlue['status'])->toBe('succeeded')
        ->and($updates)->toHaveCount(1)
        ->and($state['domains']['nimipalvelin.fi']['ns'])->toBe(['ns1.northname.example', 'ns1.nimipalvelin.fi'])
        ->and($state['hosts']['ns1.nimipalvelin.fi'])->toBe(['192.0.2.20'])
        ->and($this->epp->events('host_update'))->toHaveCount(1);
});

it('adds and removes a DS record, and repeating either is not an error', function () {
    register($this, 'dnssec.fi', fiCompany(), [ns('ns1.northname.example')]);
    $ds = ['key_tag' => 10768, 'algorithm' => 13, 'digest_type' => 2, 'digest' => 'b4c8c1fe2e7477127b27115656ad6256f424625bf5c1e2770ce6d6e37df61d17'];

    $added = runJob($this, 'domain.add_ds', ['domain' => 'dnssec.fi', 'ds' => $ds]);
    $addedAgain = runJob($this, 'domain.add_ds', ['domain' => 'dnssec.fi', 'ds' => $ds]);
    $info = runJob($this, 'domain.info', ['domain' => 'dnssec.fi']);
    $removed = runJob($this, 'domain.remove_ds', ['domain' => 'dnssec.fi', 'ds' => $ds]);
    $removedAgain = runJob($this, 'domain.remove_ds', ['domain' => 'dnssec.fi', 'ds' => $ds]);

    expect([$added['status'], $addedAgain['status'], $removed['status'], $removedAgain['status']])->toBe(['succeeded', 'succeeded', 'succeeded', 'succeeded'])
        ->and($info['result']['ds_records'])->toBe([$ds])
        ->and($this->epp->state()['domains']['dnssec.fi']['ds'])->toBe([])
        ->and(array_filter($this->epp->events('domain_update'), fn (array $event): bool => $event['kinds'] === ['ds']))->toHaveCount(3);
});

it('sets a fresh transfer key on request, and locking removes it again', function () {
    register($this, 'avain.fi', fiCompany());

    $key = runJob($this, 'domain.auth_code', ['domain' => 'avain.fi']);
    $unlocked = runJob($this, 'domain.info', ['domain' => 'avain.fi']);
    $lock = runJob($this, 'domain.set_lock', ['domain' => 'avain.fi', 'locked' => true]);
    $locked = runJob($this, 'domain.info', ['domain' => 'avain.fi']);

    expect($key['result']['auth_code'])->toMatch('/^(?=.*[a-z])(?=.*[A-Z])(?=.*\d)(?=.*[^A-Za-z0-9]).{20}$/')
        ->and($unlocked['result']['transfer_locked'])->toBeFalse()
        ->and($lock['status'])->toBe('succeeded')
        ->and($locked['result']['transfer_locked'])->toBeTrue()
        ->and(logText($this->log))->not->toContain($key['result']['auth_code']);
});

it('always makes transfer keys Traficom accepts', function () {
    foreach (range(1, 200) as $ignored) {
        expect(Domains::transferKey())->toMatch('/^(?=.*[a-z])(?=.*[A-Z])(?=.*\d)(?=.*[!#%()*+\-.:=@_])[A-Za-z0-9!#%()*+\-.:=@_]{20}$/');
    }
});

it('transfers a domain in with the right key, and refuses a wrong one', function () {
    $wrong = runJob($this, 'domain.transfer', ['domain' => 'siirto.fi', 'auth_code' => 'Vaara-Avain-2026!', 'years' => 1, 'contacts' => null]);
    $right = runJob($this, 'domain.transfer', ['domain' => 'siirto.fi', 'auth_code' => 'Oikea-Avain-2026!', 'years' => 1, 'contacts' => null]);
    $status = runJob($this, 'domain.transfer_status', ['domain' => 'siirto.fi']);
    $never = runJob($this, 'domain.transfer_status', ['domain' => 'varattu.fi']);

    expect($wrong['error'])->toMatchArray(['kind' => 'permanent', 'code' => 'auth_code_invalid'])
        ->and($right['result'])->toBe(['domain' => 'siirto.fi', 'state' => 'completed', 'expires_at' => '2028-03-01T08:00:00+00:00', 'registry_id' => null])
        ->and($status['result']['state'])->toBe('completed')
        ->and($never['result']['state'])->toBe('cancelled')
        ->and(logText($this->log))->not->toContain('Oikea-Avain-2026!');
});

it('changes the registrant when the business ID stays the same, and asks for a person otherwise', function () {
    register($this, 'haltija.fi', fiCompany(42));

    $sameBusiness = runJob($this, 'domain.update_contacts', ['domain' => 'haltija.fi', 'contacts' => contactSet(fiCompany(44, ['address' => ['line1' => 'Uusikatu 5', 'line2' => null, 'city' => 'Espoo', 'postal_code' => '02100', 'state' => null, 'country_code' => 'FI']]))]);
    $person = runJob($this, 'domain.update_contacts', ['domain' => 'haltija.fi', 'contacts' => contactSet(fiPerson(45))]);

    expect($sameBusiness['result'])->toBe(['contact_handles' => [['contact_id' => 44, 'handle' => 'C5195178']]])
        ->and($this->epp->state()['domains']['haltija.fi']['registrant'])->toBe('C5195178')
        ->and($person['error'])->toMatchArray(['kind' => 'needs_human', 'code' => 'registrant_change_needs_key']);
});

it('gives a domain to another holder with the key Traficom emails to the present one', function () {
    register($this, 'uusihaltija.fi', fiCompany(42));
    $change = fn (?string $key): ?array => runJob($this, 'domain.change_holder', ['domain' => 'uusihaltija.fi', 'contacts' => contactSet(fiPerson(45)), 'holder_key' => $key]);

    $asked = $change(null);
    expect($asked['result'])->toBe(['state' => 'key_sent', 'contact_handles' => [['contact_id' => 45, 'handle' => 'C5195178']]])
        ->and($this->epp->state()['domains']['uusihaltija.fi'])->toMatchArray(['registrant' => 'C5195177', 'holder_key' => 'emailed']);

    $wrong = $change('Vaara-Avain-2026!');
    expect($wrong['error'])->toMatchArray(['kind' => 'permanent', 'code' => 'holder_key_invalid'])
        ->and($this->epp->state()['domains']['uusihaltija.fi']['registrant'])->toBe('C5195177');

    $right = $change('Haltijan-Avain-2026!');
    $repeated = $change('Haltijan-Avain-2026!');

    expect($right['result']['state'])->toBe('done')
        ->and($repeated['result']['state'])->toBe('done')
        ->and($this->epp->state()['domains']['uusihaltija.fi'])->toMatchArray(['registrant' => 'C5195178', 'holder_key' => null])
        ->and(logText($this->log))->not->toContain('Haltijan-Avain-2026!')->not->toContain('Vaara-Avain-2026!');
});

it('needs no key for another record of the same organisation', function () {
    register($this, 'samahaltija.fi', fiCompany(42));

    $result = runJob($this, 'domain.change_holder', ['domain' => 'samahaltija.fi', 'contacts' => contactSet(fiCompany(44)), 'holder_key' => null]);

    expect($result['result']['state'])->toBe('done')
        ->and($this->epp->state()['domains']['samahaltija.fi']['registrant'])->toBe('C5195178');
});

it('puts the nameservers back when a transfer has dropped them, and leaves the ones that stayed', function () {
    $epp = new MockEppServer(['foreign' => 'siirto.fi:Oikea-Avain-2026!,keeps-siirto.fi:Oikea-Avain-2026!']);
    $this->api->epp = mockEppSettings($epp->port);
    sendPassword($this);
    $before = [ns('ns1.old.example'), ns('ns2.old.example')];

    foreach (['siirto.fi', 'keeps-siirto.fi'] as $domain) {
        $result = runJob($this, 'domain.transfer', ['domain' => $domain, 'auth_code' => 'Oikea-Avain-2026!', 'years' => 1, 'contacts' => null, 'nameservers' => $before]);

        expect($result['result']['state'])->toBe('completed')
            ->and($epp->state()['domains'][$domain]['ns'])->toBe(['ns1.old.example', 'ns2.old.example']);
    }

    expect($epp->events('domain_update'))->toHaveCount(1);
});

it('leaves poll messages for later when jobs need the EPP allowance', function () {
    $this->config = workerConfig(['EPP_MESSAGES_PER_MINUTE' => '4']);
    $this->worker = testWorker($this->api, $this->config, $this->clock, $this->log);
    $epp = new MockEppServer(['poll' => 2]);
    $this->api->epp = mockEppSettings($epp->port);
    sendPassword($this);

    expect($this->worker->forwardPollMessages())->toBe(0)
        ->and($epp->events('poll_req'))->toBe([])
        ->and($epp->state()['poll'])->toHaveCount(2);
});

it('forwards poll messages to server and acknowledges only what server stored', function () {
    $epp = new MockEppServer(['poll' => 3]);
    $this->api->epp = mockEppSettings($epp->port);
    $this->api->refusePollMessages = true;
    $this->worker->heartbeat();
    $this->worker->cycle();

    $refused = $this->worker->forwardPollMessages();

    $this->api->refusePollMessages = false;
    $forwarded = $this->worker->forwardPollMessages();

    expect($refused)->toBe(0)
        ->and($forwarded)->toBe(3)
        ->and($this->api->pollMessages)->toHaveCount(3)
        ->and(array_values($this->api->pollMessages)[0])->toMatchArray([
            'message_id' => '00000000-0000-4000-8000-000000000001',
            'text' => 'Domain transferred',
            'object' => 'siirretty.fi',
            'queued_at' => '2026-09-16T09:01:00+00:00',
            'remaining' => 3,
        ])
        ->and($epp->state()['poll'])->toBe([])
        ->and($epp->events('poll_ack'))->toHaveCount(3);
});
