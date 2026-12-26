<?php

use App\Enums\DomainStatus;
use App\Enums\OrderItemStatus;
use App\Enums\OrderItemType;
use App\Enums\OrderStatus;
use App\Enums\RegistryBackend;
use App\Enums\RegistryOperationStatus;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\Contact;
use App\Models\ContactRegistryHandle;
use App\Models\Domain;
use App\Models\NodeJob;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\RegistryOperation;
use App\Models\Tld;
use App\Models\User;
use App\Node\Sleeper;
use App\Orders\OrderFulfilment;
use App\Registry\Data\ContactData;
use App\Registry\Data\ContactSet;
use App\Registry\Data\DsData;
use App\Registry\Data\TransferState;
use App\Registry\Dynadot\DynadotBackend;
use App\Registry\Dynadot\DynadotBalance;
use App\Registry\Pipeline\TransferPoller;
use App\Registry\RegistryError;
use App\Settings\SettingsRepository;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\Support\RecordingSleeper;

beforeEach(function () {
    $settings = app(SettingsRepository::class);
    $settings->set('registries', 'dynadot_api_key', 'SANDBOX-KEY-1234567890', null, secret: true);
    $settings->set('registries', 'dynadot_sandbox', true, null);
    app()->instance(Sleeper::class, new RecordingSleeper);
});

it('creates a Dynadot contact record once and reuses it afterwards', function () {
    fakeDynadot(['create_contact' => 'create_contact_success', 'set_whois' => 'set_whois_success']);
    $contacts = registrantContacts();

    app(DynadotBackend::class)->setContacts('uusinimi.com', $contacts);
    app(DynadotBackend::class)->setContacts('toinen.com', $contacts);

    $handle = ContactRegistryHandle::query()->sole();

    expect($handle->handle)->toBe('3084')
        ->and($handle->backend)->toBe(RegistryBackend::Dynadot)
        ->and($handle->synced_at)->not->toBeNull();

    // One contact record, then the stored ID for every later call.
    expect(collect(Http::recorded())->filter(fn (array $pair): bool => (dynadotQuery($pair[0])['command'] ?? '') === 'create_contact'))->toHaveCount(1);

    Http::assertSent(function (Request $request): bool {
        $query = dynadotQuery($request);

        return ($query['command'] ?? '') !== 'set_whois'
            || ($query['registrant_contact'] ?? null) === '3084' && ($query['billing_contact'] ?? null) === '3084';
    });
});

it('sends a corrected contact to Dynadot again, whole, and only once (P53)', function () {
    fakeDynadot(['create_contact' => 'create_contact_success', 'set_whois' => 'set_whois_success', 'edit_contact' => 'edit_contact_success']);
    $contacts = registrantContacts();
    app(DynadotBackend::class)->setContacts('uusinimi.com', $contacts);

    // The holder corrects their address a little later.
    $this->travel(5)->minutes();
    $contact = Contact::query()->findOrFail($contacts->registrant->contactId);
    $contact->update(['address_line1' => 'Uusikatu 2']);
    $corrected = new ContactSet(ContactData::fromContact($contact));

    app(DynadotBackend::class)->setContacts('uusinimi.com', $corrected);
    app(DynadotBackend::class)->setContacts('toinen.com', $corrected);

    $edits = collect(Http::recorded())->filter(fn (array $pair): bool => (dynadotQuery($pair[0])['command'] ?? '') === 'edit_contact');

    expect($edits)->toHaveCount(1)
        ->and(dynadotQuery($edits->first()[0])['contact_id'] ?? null)->toBe('3084')
        ->and(dynadotQuery($edits->first()[0])['address1'] ?? null)->toBe('Uusikatu 2');
});

it('sends the phone number the way Dynadot wants it', function () {
    fakeDynadot(['create_contact' => 'create_contact_success', 'set_whois' => 'set_whois_success']);

    app(DynadotBackend::class)->setContacts('uusinimi.com', registrantContacts());

    Http::assertSent(function (Request $request): bool {
        $query = dynadotQuery($request);

        return ($query['command'] ?? '') !== 'create_contact'
            || (($query['phonecc'] ?? null) === '358' && ($query['phonenum'] ?? null) === '401234567' && ($query['country'] ?? null) === 'FI');
    });
});

it('asks for a phone number it can read', function () {
    fakeDynadot(['create_contact' => 'create_contact_success']);
    $contact = Contact::factory()->create(['phone' => 'call me maybe', 'country_code' => 'FI']);
    $contacts = new ContactSet(ContactData::fromContact($contact));

    expect(fn () => app(DynadotBackend::class)->setContacts('uusinimi.com', $contacts))
        ->toThrow(fn (RegistryError $error) => expect($error->errorCode)->toBe('contact_phone_invalid'));
});

it('publishes and clears DNSSEC', function () {
    fakeDynadot(['set_dnssec' => 'set_dnssec_success', 'clear_dnssec' => 'clear_dnssec_success']);
    $backend = app(DynadotBackend::class);
    $ds = new DsData(55648, 13, 2, str_repeat('ca', 32));

    $backend->addDs('uusinimi.com', $ds);
    $backend->removeDs('uusinimi.com', $ds);

    Http::assertSent(function (Request $request): bool {
        $query = dynadotQuery($request);

        return ($query['command'] ?? '') !== 'set_dnssec'
            || (($query['domain_name'] ?? null) === 'uusinimi.com'
                && ($query['key_tag'] ?? null) === '10768'
                && ($query['algorithm'] ?? null) === '13'
                && ($query['digest_type'] ?? null) === '2');
    });
});

it('treats a domain that is already locked as locked', function () {
    fakeDynadot(['lock_domain' => 'lock_already']);

    app(DynadotBackend::class)->setLock('uusinimi.com', true);

    expect(true)->toBeTrue(); // No exception: repeating the operation is not a failure.
});

it('clears DNSSEC with the parameter name the API really wants', function () {
    fakeDynadot(['clear_dnssec' => 'clear_dnssec_success']);

    app(DynadotBackend::class)->removeDs('uusinimi.com', new DsData(55648, 13, 2, str_repeat('ca', 32)));

    Http::assertSent(function (Request $request): bool {
        $query = dynadotQuery($request);

        return ($query['command'] ?? '') !== 'clear_dnssec' || ($query['domain_name'] ?? null) === 'uusinimi.com';
    });
});

it('reads the real transfer status', function (string $fixture, TransferState $state) {
    fakeDynadot(['get_transfer_status' => $fixture, 'domain_info' => 'domain_info_owned']);

    expect(app(DynadotBackend::class)->transferStatus('uusinimi.com')->state)->toBe($state);
})->with([
    'still waiting' => ['transfer_status_waiting', TransferState::Pending],
    'approved' => ['transfer_status_approved', TransferState::Completed],
    'no order, but the domain is ours' => ['transfer_status_none', TransferState::Completed],
]);

it('treats a vanished transfer order for a domain we do not have as cancelled', function () {
    fakeDynadot(['get_transfer_status' => 'transfer_status_none', 'domain_info' => 'domain_info_not_found']);

    expect(app(DynadotBackend::class)->transferStatus('siirto.com')->state)->toBe(TransferState::Cancelled);
});

it('marks premium names, which cannot be ordered automatically', function () {
    fakeDynadot(['search' => ['search_premium', 'search_not_premium']]);

    $results = app(DynadotBackend::class)->check(['kahvi.com', 'coffee.com']);

    expect($results['kahvi.com']->premium)->toBeTrue()
        ->and($results['coffee.com']->premium)->toBeFalse()
        ->and($results['coffee.com']->available)->toBeTrue();
});

it('warns staff when the prepaid balance is running out', function () {
    $staff = User::factory()->staff()->create();
    fakeDynadot(['get_account_balance' => 'account_balance']);

    $result = app(DynadotBalance::class)->check();

    expect($result['balance_cents'])->toBe(1840)
        ->and($result['low'])->toBeTrue()
        ->and($staff->notifications()->count())->toBe(1)
        ->and((string) json_encode($staff->notifications()->first()?->data, JSON_UNESCAPED_UNICODE))->toContain('€18.40')
        ->and(AuditLog::query()->where('event', 'registry.dynadot_low_balance')->count())->toBe(1);
});

it('says nothing while there is money in the account', function () {
    $staff = User::factory()->staff()->create();
    fakeDynadot(['get_account_balance' => 'account_balance_healthy']);

    $this->artisan('dynadot:check-balance')->assertSuccessful();

    expect($staff->notifications()->count())->toBe(0);
});

it('asks about transfers that are still waiting, once an hour', function () {
    $tld = Tld::factory()->create(['name' => 'com', 'backend' => RegistryBackend::Dynadot]);
    $domain = Domain::factory()->for($tld)->create(['name' => 'siirto.com', 'unicode_name' => 'siirto.com', 'status' => DomainStatus::TransferPending]);
    Domain::factory()->for($tld)->create(['status' => DomainStatus::Active]);
    fakeDynadot(['get_transfer_status' => 'transfer_status_waiting']);

    $first = app(TransferPoller::class)->poll();
    $second = app(TransferPoller::class)->poll();

    $operation = RegistryOperation::query()->sole();

    expect($first['checked'])->toBe(1)
        ->and($second['checked'])->toBe(1)
        ->and($operation->domain_id)->toBe($domain->id)
        ->and($operation->status)->toBe(RegistryOperationStatus::Succeeded)
        ->and($domain->fresh()?->status)->toBe(DomainStatus::TransferPending);
});

it('flags a transfer that has been waiting far too long', function () {
    $staff = User::factory()->staff()->create();
    $tld = Tld::factory()->create(['name' => 'com', 'backend' => RegistryBackend::Dynadot]);
    $domain = Domain::factory()->for($tld)->create(['name' => 'jumissa.com', 'unicode_name' => 'jumissa.com', 'status' => DomainStatus::TransferPending]);
    $domain->forceFill(['updated_at' => now()->subDays(30)])->saveQuietly();
    fakeDynadot(['get_transfer_status' => 'transfer_status_waiting']);

    $first = app(TransferPoller::class)->poll();
    $second = app(TransferPoller::class)->poll();

    expect($first['stale'])->toBe(1)
        ->and($second['stale'])->toBe(0)
        ->and($staff->notifications()->count())->toBe(1)
        ->and(AuditLog::query()->where('event', 'registry.transfer_stale')->count())->toBe(1);
});

it('keeps what we know of the lock when the answer to a renewal says nothing about it (P74)', function (bool $locked) {
    fakeDynadot(['renew' => 'renew_success']);
    $tld = Tld::factory()->create(['name' => 'com', 'backend' => RegistryBackend::Dynadot]);
    $domain = Domain::factory()->for($tld)->create(['name' => 'uusinimi.com', 'status' => DomainStatus::Active, 'expires_at' => '2026-09-16 12:00:00', 'transfer_lock' => $locked]);
    $order = Order::factory()->for($domain->account)->create(['status' => OrderStatus::Paid, 'subtotal_cents' => 1500, 'total_cents' => 1500, 'paid_at' => now()]);
    OrderItem::factory()->for($order)->for($tld)->create(['type' => OrderItemType::Renew, 'domain_id' => $domain->id, 'domain_name' => 'uusinimi.com', 'years' => 1, 'status' => OrderItemStatus::Pending]);

    app(OrderFulfilment::class)->start($order);

    expect($order->fresh()?->status)->toBe(OrderStatus::Completed)
        ->and($domain->refresh()->expires_at?->year)->toBe(2027)
        ->and((bool) $domain->getAttribute('transfer_lock'))->toBe($locked);
})->with(['locked' => true, 'unlocked' => false]);

it('registers a .com order end to end, creating the customer contact at Dynadot', function () {
    fakeDynadot([
        'create_contact' => 'create_contact_success',
        'register' => 'register_success',
        'set_ns' => 'set_ns_success',
    ]);

    $account = Account::factory()->create();
    Contact::factory()->for($account)->create(['is_default' => true, 'phone' => '+358401234567', 'country_code' => 'FI']);
    $tld = Tld::factory()->create(['name' => 'com', 'backend' => RegistryBackend::Dynadot]);
    $order = Order::factory()->for($account)->create(['status' => OrderStatus::Paid, 'subtotal_cents' => 1500, 'total_cents' => 1500, 'paid_at' => now()]);
    OrderItem::factory()->for($order)->for($tld)->create([
        'type' => OrderItemType::Register,
        'domain_name' => 'uusinimi.com',
        'years' => 1,
        'status' => OrderItemStatus::Pending,
    ]);

    app(OrderFulfilment::class)->start($order);

    $domain = Domain::query()->where('name', 'uusinimi.com')->sole();

    expect(RegistryOperation::query()->sole()->status)->toBe(RegistryOperationStatus::Succeeded)
        ->and($domain->status)->toBe(DomainStatus::Active)
        ->and($domain->expires_at)->not->toBeNull()
        ->and($order->fresh()?->status)->toBe(OrderStatus::Completed)
        ->and(ContactRegistryHandle::query()->count())->toBe(1)
        ->and(NodeJob::query()->count())->toBe(0);

    Http::assertSent(function (Request $request): bool {
        $query = dynadotQuery($request);

        return ($query['command'] ?? '') !== 'register' || ($query['registrant_contact'] ?? null) === '3084';
    });
});
