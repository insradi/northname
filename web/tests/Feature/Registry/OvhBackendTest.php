<?php

use App\Dns\Fake\FakeDnsProvider;
use App\Enums\CostSource;
use App\Enums\DriftField;
use App\Enums\PriceAction;
use App\Enums\RegistryBackend as BackendName;
use App\Enums\RegistryOperationStatus;
use App\Enums\RegistryOperationType;
use App\Livewire\Storefront\DomainSearch;
use App\Models\Account;
use App\Models\Contact;
use App\Models\ContactRegistryHandle;
use App\Models\Domain;
use App\Models\OvhTask;
use App\Models\RegistryOperation;
use App\Models\Tld;
use App\Models\TldCost;
use App\Models\User;
use App\NameWatch\NameLookup;
use App\Registry\Data\ContactData;
use App\Registry\Data\ContactSet;
use App\Registry\Data\DnskeyData;
use App\Registry\Data\DsData;
use App\Registry\Data\Nameserver;
use App\Registry\Data\RegisterRequest;
use App\Registry\Data\TransferRequest;
use App\Registry\Data\TransferState;
use App\Registry\Ovh\OvhBackend;
use App\Registry\Ovh\OvhBalance;
use App\Registry\Ovh\OvhCredentialCheck;
use App\Registry\Ovh\OvhPriceSync;
use App\Registry\Ovh\OvhTasks;
use App\Registry\Pipeline\CurrentOperation;
use App\Registry\RegistryError;
use App\Registry\RegistryErrorKind;
use Carbon\CarbonImmutable;
use Filament\Notifications\DatabaseNotification;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;
use Tests\Support\FakeOvh;

/*
 * P28: .ovh and the other endings OVH sells. Two things are different from the other adapters — ordering goes
 * through OVH's cart, which is also where the price is checked before anything is bought, and the registry work is
 * a task that finishes later, which parks the operation in the pipeline's `waiting` status.
 */

beforeEach(function () {
    Notification::fake();
    $this->ovh = FakeOvh::install();

    $this->tld = Tld::query()->create([
        'name' => 'ovh',
        'backend' => BackendName::Ovh,
        'is_active' => true,
        'supports_idn' => false,
        'allowed_years' => [1, 2, 3],
        'supports_dnssec' => true,
    ]);

    foreach ([PriceAction::Register, PriceAction::Renew, PriceAction::Transfer] as $action) {
        foreach ([1, 2] as $years) {
            TldCost::factory()->for($this->tld)->create([
                'action' => $action,
                'years' => $years,
                'cost_cents' => 239 * $years,
            ]);
        }
    }
});

function ovhBackend(): OvhBackend
{
    return app(OvhBackend::class);
}

/**
 * A holder that exists in the database, because OVH needs a contact record of its own for it.
 */
function ovhContacts(): ContactSet
{
    $contact = Contact::factory()->for(Account::factory())->create([
        'country_code' => 'FI',
        'city' => 'Helsinki',
        'phone' => '+358401234567',
    ]);

    $data = ContactData::fromContact($contact);

    return new ContactSet($data, $data, $data);
}

it('reads availability from the offer OVH makes, and reports a taken name as unavailable', function () {
    $this->ovh->taken('varattu.ovh');

    $results = ovhBackend()->check(['vapaa.ovh', 'varattu.ovh']);

    expect($results)->toHaveKeys(['vapaa.ovh', 'varattu.ovh'])
        ->and($results['vapaa.ovh']->available)->toBeTrue()
        ->and($results['vapaa.ovh']->premium)->toBeFalse()
        // `ga` is OVH's word for general availability, so nothing needs saying about the phase.
        ->and($results['vapaa.ovh']->reason)->toBeNull()
        ->and($results['varattu.ovh']->available)->toBeFalse();
});

it('never calls a name taken because OVH offers nothing for it, and doesn’t keep asking', function () {
    $this->ovh->taken('varattu.ovh')->silentAbout('hiljaa.ovh');
    $results = ovhBackend()->check(['hiljaa.ovh', 'varattu.ovh']);

    expect($results['hiljaa.ovh']->unknown)->toBeTrue()
        ->and($results['hiljaa.ovh']->reason)->toBe('OVH offers neither to register hiljaa.ovh nor to transfer it.')
        ->and($results['varattu.ovh']->unknown)->toBeFalse();

    // The search says "Try later" at the first answer, and keeps that for a minute like any other.
    $search = Livewire::test(DomainSearch::class, ['locale' => 'en'])->set('query', 'hiljaa.ovh')->call('search')->call('resolve')->assertSee('Try later');
    $asked = count($this->ovh->calls);
    $search->call('resolve')->call('search')->call('resolve');

    expect(array_column($search->get('results'), 'status'))->toBe(['unknown'])
        ->and(count($this->ovh->calls))->toBe($asked)
        // The watch learns nothing either, and says why to staff.
        ->and(app(NameLookup::class)->look($this->tld, ['hiljaa.ovh' => false])['hiljaa.ovh'])->toBe('OVH offers neither to register hiljaa.ovh nor to transfer it.');
});

it('flags a name OVH asks far more for as premium, and says which launch phase a name is in', function () {
    $this->ovh->price = 99.00;
    $this->ovh->phase = 'sunrise';

    $result = ovhBackend()->check(['kallisnimi.ovh'])['kallisnimi.ovh'];

    // OVH does not label premium names; it simply asks more than the ending's standard fee.
    expect($result->premium)->toBeTrue()
        ->and($result->reason)->toContain('sunrise');
});

it('registers through the cart and reports the domain once OVH has finished the task', function () {
    $info = ovhBackend()->register(new RegisterRequest('uusi.ovh', 2, ovhContacts(), [
        new Nameserver('ns1.northname.example'),
        new Nameserver('ns2.northname.example'),
    ]));

    expect($info->domain)->toBe('uusi.ovh')
        ->and($info->expiresAt?->toDateString())->toBe(now()->addYears(2)->toDateString())
        ->and(array_map(fn (Nameserver $ns): string => $ns->hostname, $info->nameservers))->toBe(['ns1.northname.example', 'ns2.northname.example'])
        ->and(array_map(fn ($domain) => $domain->domain, ovhBackend()->listDomains()))->toContain('uusi.ovh');

    // The holder became an OVH contact record, kept for the next order.
    expect(ContactRegistryHandle::query()->where('backend', BackendName::Ovh->value)->count())->toBe(1);

    $paths = array_column($this->ovh->calls, 'path');

    expect($paths)->toContain('/order/cart')
        ->and($paths)->toContain('/me/contact');
});

it('refuses to register a name OVH does not offer, with a permanent error', function () {
    $this->ovh->taken('varattu.ovh');

    expect(fn () => ovhBackend()->register(new RegisterRequest('varattu.ovh', 1, ovhContacts())))
        ->toThrow(function (RegistryError $error) {
            expect($error->kind)->toBe(RegistryErrorKind::Permanent)
                ->and($error->errorCode)->toBe(RegistryError::DOMAIN_NOT_AVAILABLE);
        });
});

it('reports a domain outside the account as not found', function () {
    expect(fn () => ovhBackend()->info('ei-meidan.ovh'))
        ->toThrow(fn (RegistryError $error) => expect($error->isNotFound())->toBeTrue());
});

it('buys nothing when OVH quotes a price the catalogue does not know', function () {
    $this->ovh->price = 39.90;

    expect(fn () => ovhBackend()->register(new RegisterRequest('kallis.ovh', 1, ovhContacts())))
        ->toThrow(function (RegistryError $error) {
            expect($error->kind)->toBe(RegistryErrorKind::NeedsHuman)
                ->and($error->errorCode)->toBe('ovh_price_changed')
                ->and($error->getMessage())->toContain('39.90');
        });

    expect(array_column($this->ovh->calls, 'path'))->not->toContain('/order/cart/checkout')
        ->and($this->ovh->domains)->toBe([]);
});

it('renews from the expiry OVH knows, and refuses a stale one', function () {
    $registered = ovhBackend()->register(new RegisterRequest('jatkuva.ovh', 1, ovhContacts()));
    $expiry = $registered->expiresAt;

    expect($expiry)->toBeInstanceOf(CarbonImmutable::class);

    $renewed = ovhBackend()->renew('jatkuva.ovh', 2, $expiry);

    expect($renewed->expiresAt?->toDateString())->toBe($expiry->addYearsNoOverflow(2)->toDateString());

    // The second attempt carries the old expiry, so it must not add another period.
    expect(fn () => ovhBackend()->renew('jatkuva.ovh', 2, $expiry))
        ->toThrow(fn (RegistryError $error) => expect($error->kind)->toBe(RegistryErrorKind::Permanent));
});

it('changes nameservers and the lock, and returns the transfer code', function () {
    ovhBackend()->register(new RegisterRequest('muutos.ovh', 1, ovhContacts()));

    ovhBackend()->setNameservers('muutos.ovh', [new Nameserver('a.example.net'), new Nameserver('b.example.net')]);
    ovhBackend()->setLock('muutos.ovh', true);

    $info = ovhBackend()->info('muutos.ovh');

    expect(array_map(fn (Nameserver $ns): string => $ns->hostname, $info->nameservers))->toBe(['a.example.net', 'b.example.net'])
        ->and($info->transferLocked)->toBeTrue()
        ->and(ovhBackend()->authCode('muutos.ovh'))->toBeString()->not->toBeEmpty();

    ovhBackend()->setLock('muutos.ovh', false);

    expect(ovhBackend()->info('muutos.ovh')->transferLocked)->toBeFalse();
});

it('asks for a person for DNSSEC, because OVH publishes from the DNSKEY and not from a DS record', function () {
    ovhBackend()->register(new RegisterRequest('avain.ovh', 1, ovhContacts()));
    $ds = new DsData(12345, 13, 2, str_repeat('AB', 32));

    expect(fn () => ovhBackend()->addDs('avain.ovh', $ds))
        ->toThrow(function (RegistryError $error) {
            expect($error->kind)->toBe(RegistryErrorKind::NeedsHuman)
                ->and($error->errorCode)->toBe('ovh_dnssec_needs_dnskey');
        });

    // Removing one that was never published is not an error, and nothing is sent to OVH for it.
    ovhBackend()->removeDs('avain.ovh', $ds);

    expect(ovhBackend()->info('avain.ovh')->dsRecords)->toBe([]);
});

it('publishes DNSSEC from the key when Northname DNS sends it along, and keeps the other keys when one goes (P41)', function () {
    ovhBackend()->register(new RegisterRequest('avain.ovh', 1, ovhContacts()));
    $first = FakeDnsProvider::keyFor('avain.ovh');
    $second = new DnskeyData(257, 13, base64_encode(hash('sha512', 'another key', true)));

    ovhBackend()->addDs('avain.ovh', $first->ds);
    ovhBackend()->addDs('avain.ovh', $first->ds);
    ovhBackend()->addDs('avain.ovh', $second->ds('avain.ovh'));

    $published = ovhBackend()->info('avain.ovh')->dsRecords;

    // OVH works out the DS record from the key it was given, so what comes back is the same DS record.
    expect($published)->toHaveCount(2)
        ->and($published[0]->equals($first->ds))->toBeTrue()
        ->and($published[0]->key?->publicKey)->toBe($first->dnskey->publicKey)
        ->and($published[1]->key?->publicKey)->toBe($second->publicKey)
        ->and(count(array_filter($this->ovh->calls, fn (array $call): bool => $call['method'] === 'POST' && str_ends_with($call['path'], '/dsRecord'))))->toBe(2);

    ovhBackend()->removeDs('avain.ovh', $first->ds);

    $left = ovhBackend()->info('avain.ovh')->dsRecords;

    expect($left)->toHaveCount(1)
        ->and($left[0]->key?->publicKey)->toBe($second->publicKey);

    // A key that isn't the one the DS record was made from is never sent as if it were.
    expect(fn () => ovhBackend()->addDs('avain.ovh', new DsData($first->ds->keyTag, 13, 2, str_repeat('ab', 32), $first->dnskey)))
        ->toThrow(function (RegistryError $error) {
            expect($error->errorCode)->toBe('ovh_dnssec_needs_dnskey');
        });
});

it('keeps the holder’s OVH contact record in step and leaves the account roles to the shop’s own handle', function () {
    $contacts = ovhContacts();
    ovhBackend()->register(new RegisterRequest('yhteys.ovh', 1, $contacts));

    ovhBackend()->setContacts('yhteys.ovh', $contacts);

    $paths = array_column($this->ovh->calls, 'path');

    expect($paths)->toContain('/domain/yhteys.ovh/changeContact')
        ->and(collect($paths)->filter(fn (string $path): bool => str_starts_with($path, '/me/contact/'))->isNotEmpty())->toBeTrue();
});

it('parks a registration OVH has not finished yet, and completes it when the task is done', function () {
    $this->ovh->finishTasksAtOnce = false;

    [$operation, $domain] = ovhOperation('hidas.ovh');

    // Placing the order succeeds, but the registry work is still running: the pipeline waits, it does not fail.
    $error = null;

    try {
        app(CurrentOperation::class)->during($operation, fn () => ovhBackend()->register(
            new RegisterRequest('hidas.ovh', 1, ovhContacts()),
        ));
    } catch (RegistryError $thrown) {
        $error = $thrown;
    }

    expect($error)->toBeInstanceOf(RegistryError::class)
        ->and($error->kind)->toBe(RegistryErrorKind::Waiting)
        ->and(OvhTask::query()->sole()->domain)->toBe('hidas.ovh')
        ->and(OvhTask::query()->sole()->registry_operation_id)->toBe($operation->id);

    // The runner parks an operation that answered `waiting`; here that step is made by hand.
    $operation->update(['status' => RegistryOperationStatus::Waiting]);

    // OVH finishes, and the poller closes the operation as if the registry had answered at once.
    $this->ovh->completeTasks();
    $result = app(OvhTasks::class)->poll();

    expect($result)->toMatchArray(['checked' => 1, 'finished' => 1, 'failed' => 0])
        ->and($operation->fresh()->status)->toBe(RegistryOperationStatus::Succeeded)
        ->and($domain->fresh()->expires_at?->toDateString())->toBe(now()->addYear()->toDateString());
});

it('fails the operation when OVH gives up on the task', function () {
    $this->ovh->finishTasksAtOnce = false;
    [$operation] = ovhOperation('epaonnistuu.ovh');

    try {
        app(CurrentOperation::class)->during($operation, fn () => ovhBackend()->register(
            new RegisterRequest('epaonnistuu.ovh', 1, ovhContacts()),
        ));
    } catch (RegistryError) {
        // Expected: the operation is waiting.
    }

    $operation->update(['status' => RegistryOperationStatus::Waiting]);
    $this->ovh->failTasks();
    $result = app(OvhTasks::class)->poll();

    expect($result['failed'])->toBe(1)
        ->and($operation->fresh()->status)->toBe(RegistryOperationStatus::Failed);
});

it('orders a transfer and follows it to completion', function () {
    $this->ovh->finishTasksAtOnce = false;
    $this->ovh->taken('siirto.ovh');

    $transfer = ovhBackend()->transfer(new TransferRequest('siirto.ovh', 'AUTH-CODE-1', 1, ovhContacts()));

    expect($transfer->state)->toBe(TransferState::Pending)
        ->and($transfer->registryId)->not->toBeNull()
        ->and(ovhBackend()->transferStatus('siirto.ovh')->state)->toBe(TransferState::Pending);

    $this->ovh->completeTasks();

    expect(ovhBackend()->transferStatus('siirto.ovh')->state)->toBe(TransferState::Completed);
});

it('reconciles from the account list, reads each domain with its renewal setting, and never calls an unreadable one missing (P43)', function () {
    $this->ovh->createDomain('oma.ovh', ['dns1.example.net', 'dns2.example.net']);
    $this->ovh->createDomain('itse.ovh');
    $this->ovh->createDomain('rikki.ovh');
    $this->ovh->createDomain('vieras.ovh');
    $this->ovh->automaticRenewal['itse.ovh'] = true;
    $this->ovh->unreadable = ['rikki.ovh'];

    $snapshot = ovhBackend()->snapshot(['oma.ovh', 'itse.ovh', 'rikki.ovh', 'poissa.ovh'], microtime(true) + 30);

    expect(array_keys($snapshot->found))->toBe(['oma.ovh', 'itse.ovh'])
        ->and($snapshot->missing)->toBe(['poissa.ovh'])
        ->and(array_keys($snapshot->unreadable))->toBe(['rikki.ovh'])
        ->and($snapshot->account)->toBe(['oma.ovh', 'itse.ovh', 'rikki.ovh', 'vieras.ovh'])
        ->and(array_map(fn (Nameserver $ns): string => $ns->hostname, $snapshot->found['oma.ovh']->info->nameservers))->toBe(['dns1.example.net', 'dns2.example.net'])
        ->and($snapshot->found['oma.ovh']->reports(DriftField::Ds))->toBeTrue()
        ->and($snapshot->found['oma.ovh']->autoRenew)->toBeFalse()
        // OVH would renew this one by itself and charge the account for it.
        ->and($snapshot->found['itse.ovh']->autoRenew)->toBeTrue()
        ->and($snapshot->found['itse.ovh']->reports(DriftField::AutoRenew))->toBeTrue();
});

it('syncs wholesale costs from OVH’s catalogue, telling renewal apart from registration', function () {
    $result = app(OvhPriceSync::class)->run();

    // OVH puts both under `create-default`: phase 0 is the first period, phase 1 every period after it. For .ovh
    // they really do differ — €1.99 to register, €2.99 to renew — so reading the mode alone would be wrong.
    expect($result['endings'])->toBe(1)
        ->and($this->tld->costs()->where('action', PriceAction::Register)->where('years', 1)->value('cost_cents'))->toBe(199)
        ->and($this->tld->costs()->where('action', PriceAction::Renew)->where('years', 1)->value('cost_cents'))->toBe(299)
        ->and($this->tld->costs()->where('action', PriceAction::Transfer)->where('years', 1)->value('cost_cents'))->toBe(299)
        // OVH quotes two years explicitly here, so its own price wins over the calculation.
        ->and($this->tld->costs()->where('action', PriceAction::Register)->where('years', 2)->value('cost_cents'))->toBe(398)
        // It quotes no three-year price, so that is the first year plus two renewals.
        ->and($this->tld->costs()->where('action', PriceAction::Register)->where('years', 3)->value('cost_cents'))->toBe(199 + 2 * 299)
        ->and($this->tld->costs()->where('action', PriceAction::Renew)->where('years', 3)->value('cost_cents'))->toBe(3 * 299)
        ->and($this->tld->costs()->where('action', PriceAction::Renew)->where('years', 1)->value('source'))->toBe(CostSource::OvhSync);
});

it('sees the account’s valid payment method and says nothing while it is in date', function () {
    User::factory()->staff()->create();

    // A registered card covers the orders, so prepaid credit does not matter and nobody is warned.
    expect(app(OvhBalance::class)->check())->toMatchArray([
        'payment_methods' => 1,
        'expires_on' => '2028-06-30',
        'low' => false,
        'checked' => true,
        'problem' => null,
    ]);

    Notification::assertNothingSent();
});

it('warns before the payment method expires, and never calls a question it could not ask "no card"', function () {
    $staff = User::factory()->staff()->create();

    // A card about to run out would stop registrations silently.
    $this->ovh->paymentMethods[13123415]['expirationDate'] = now()->addDays(10)->toIso8601String();

    expect(app(OvhBalance::class)->check())->toMatchArray(['payment_methods' => 1, 'low' => false]);

    Notification::assertSentTo($staff, DatabaseNotification::class);

    // OVH refusing to answer is reported as exactly that. Reading it as "there is no way to pay" once sent somebody
    // hunting for a card that was there all along (2026-09-24).
    $this->ovh->paymentMethodsFail = true;
    $result = app(OvhBalance::class)->check();

    expect($result['payment_methods'])->toBeNull()
        ->and($result['low'])->toBeFalse()
        ->and($result['problem'])->not->toBeNull();
});

it('lists what the consumer key may do and names what is missing', function () {
    expect(app(OvhCredentialCheck::class)->run())->toMatchArray(['configured' => true, 'account' => 'nn12345-ovh', 'missing' => []]);

    // A key created too narrowly is caught before a customer's order runs into it.
    $this->ovh->credentialRules = [['method' => 'GET', 'path' => '/domain*']];
    $result = app(OvhCredentialCheck::class)->run();

    expect($result['missing'])->toContain('POST /order/cart/*')
        ->and($result['missing'])->toContain('POST /me/contact/*');
});

it('signs every request the way OVH expects, and never sends an unsigned one', function () {
    ovhBackend()->check(['allekirjoitus.ovh']);

    // `/auth/time` is how a caller learns OVH's clock, so it is the one call that carries no signature.
    Http::assertNotSent(fn (Request $request): bool => ! str_contains($request->url(), '/auth/time')
        && ! $request->hasHeader('X-Ovh-Signature'));

    Http::assertSent(fn (Request $request): bool => $request->hasHeader('X-Ovh-Application')
        && $request->hasHeader('X-Ovh-Consumer')
        && $request->hasHeader('X-Ovh-Timestamp')
        && str_starts_with((string) ($request->header('X-Ovh-Signature')[0] ?? ''), '$1$'));
});

/**
 * A queued registration operation with its domain, the way the pipeline creates one.
 *
 * @return array{RegistryOperation, Domain}
 */
function ovhOperation(string $name): array
{
    $account = Account::factory()->create();
    $tld = Tld::query()->where('name', 'ovh')->sole();

    $domain = Domain::factory()->for($account)->for($tld)->create([
        'name' => $name,
        'unicode_name' => $name,
    ]);

    $operation = RegistryOperation::factory()->for($domain)->create([
        'type' => RegistryOperationType::Register,
        'status' => RegistryOperationStatus::Queued,
    ]);

    return [$operation, $domain];
}
