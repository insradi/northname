<?php

use App\Enums\AccountRole;
use App\Enums\DomainContactRole;
use App\Enums\DomainStatus;
use App\Enums\OrderItemStatus;
use App\Enums\OrderStatus;
use App\Enums\PaymentGateway;
use App\Enums\PriceAction;
use App\Enums\RegistryBackend;
use App\Enums\RegistryOperationStatus;
use App\Models\Account;
use App\Models\Contact;
use App\Models\Domain;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\RegistryOperation;
use App\Models\Tld;
use App\Models\TldCost;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;

it('builds a full account → order → payment → domain graph', function () {
    $owner = User::factory()->create();
    $account = Account::factory()->create();
    $account->users()->attach($owner, ['role' => AccountRole::Owner->value]);

    $fi = Tld::factory()->fi()->create();
    TldCost::factory()->for($fi)->create(['action' => PriceAction::Register, 'years' => 1, 'cost_cents' => 1200]);
    $registrant = Contact::factory()->for($account)->create();

    $order = Order::factory()->for($account)->for($owner)->create([
        'status' => OrderStatus::Paid,
        'subtotal_cents' => 1500,
        'total_cents' => 1500,
        'paid_at' => now(),
    ]);
    $item = OrderItem::factory()->for($order)->for($fi)->create([
        'domain_name' => 'esimerkki.fi',
        'amount_cents' => 1500,
        'cost_cents' => 1200,
        'status' => OrderItemStatus::Completed,
    ]);
    Payment::factory()->for($account)->create(['gateway' => PaymentGateway::PayPal, 'amount_cents' => 1500]);

    $domain = Domain::factory()->for($account)->for($fi)->create([
        'name' => 'esimerkki.fi',
        'unicode_name' => 'esimerkki.fi',
        'status' => DomainStatus::Active,
        'auth_code' => 'Secret-Transfer-Key-123',
    ]);
    $item->update(['domain_id' => $domain->id]);
    $domain->contacts()->attach($registrant, ['role' => DomainContactRole::Registrant->value]);
    $domain->nameservers()->createMany([
        ['hostname' => 'ns1.northname.example', 'position' => 1],
        ['hostname' => 'ns2.northname.example', 'position' => 2],
    ]);
    $operation = RegistryOperation::factory()->for($domain)->for($item, 'orderItem')->create([
        'backend' => RegistryBackend::FiEpp,
        'status' => RegistryOperationStatus::Succeeded,
    ]);

    $domain->refresh();

    expect($account->domains()->count())->toBe(1)
        ->and($account->orders()->first()?->items()->first()?->domain?->is($domain))->toBeTrue()
        ->and((int) $account->payments()->sum('amount_cents'))->toBe(1500)
        ->and($domain->tld->backend)->toBe(RegistryBackend::FiEpp)
        ->and($domain->status)->toBe(DomainStatus::Active)
        ->and($domain->nameservers->pluck('hostname')->all())->toBe(['ns1.northname.example', 'ns2.northname.example'])
        ->and($domain->contacts->first()?->is($registrant))->toBeTrue()
        ->and($domain->registryOperations->first()?->is($operation))->toBeTrue()
        ->and($operation->uuid)->toBeString()->not->toBeEmpty()
        ->and($order->uuid)->toBeString()->not->toBeEmpty();
});

it('stores the auth code encrypted and hides it from serialization', function () {
    $domain = Domain::factory()->create(['auth_code' => 'Secret-Transfer-Key-123']);

    $raw = DB::table('domains')->where('id', $domain->id)->value('auth_code');

    expect($raw)->not->toContain('Secret-Transfer-Key-123')
        ->and($domain->fresh()?->auth_code)->toBe('Secret-Transfer-Key-123')
        ->and($domain->toArray())->not->toHaveKey('auth_code');
});

it('stores contact registry data encrypted', function () {
    $contact = Contact::factory()->create(['registry_data' => ['birth_date' => '1990-01-31']]);

    $raw = DB::table('contacts')->where('id', $contact->id)->value('registry_data');

    expect($raw)->not->toContain('1990-01-31')
        ->and($contact->fresh()?->registry_data)->toBe(['birth_date' => '1990-01-31']);
});

it('does not allow the same domain name twice', function () {
    Domain::factory()->create(['name' => 'taken.fi']);

    expect(fn () => Domain::factory()->create(['name' => 'taken.fi']))->toThrow(UniqueConstraintViolationException::class);
});
