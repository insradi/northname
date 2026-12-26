<?php

use App\Enums\DomainStatus;
use App\Enums\DriftField;
use App\Enums\NodeJobStatus;
use App\Enums\OrderItemStatus;
use App\Enums\OrderItemType;
use App\Enums\OrderStatus;
use App\Enums\RegistryBackend;
use App\Enums\RegistryOperationStatus;
use App\Models\Account;
use App\Models\Contact;
use App\Models\ContactRegistryHandle;
use App\Models\Domain;
use App\Models\NodeJob;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\RegistryOperation;
use App\Models\Tld;
use App\Node\NodeDispatcher;
use App\Node\Sleeper;
use App\Orders\OrderFulfilment;
use App\Registry\Fake\FakeBackend;
use App\Registry\Node\FiEppBackend;
use App\Registry\RegistryError;
use Illuminate\Support\Facades\DB;
use Tests\Support\CallbackSleeper;

function paidFiOrder(string $name, OrderItemType $type = OrderItemType::Register, ?Domain $domain = null): Order
{
    $account = $domain?->account ?? Account::factory()->create();
    Contact::factory()->for($account)->create(['is_default' => true, 'registry_data' => ['birth_date' => '1990-01-31']]);
    $tld = Tld::query()->where('name', 'fi')->first() ?? Tld::factory()->fi()->create();
    $order = Order::factory()->for($account)->create([
        'status' => OrderStatus::Paid,
        'subtotal_cents' => 1500,
        'total_cents' => 1500,
        'paid_at' => now(),
    ]);

    OrderItem::factory()->for($order)->for($tld)->create([
        'type' => $type,
        'domain_id' => $domain?->id,
        'domain_name' => $name,
        'years' => 1,
        'status' => OrderItemStatus::Pending,
    ]);

    return $order;
}

it('registers a .fi domain end to end through the simulated EPP worker', function () {
    $worker = simulatedNode();
    $order = paidFiOrder('solmu.fi');

    app(OrderFulfilment::class)->start($order);

    $operation = RegistryOperation::query()->sole();
    $job = NodeJob::query()->sole();
    $sent = $worker->lastPayload('domain.create');

    expect($operation->status)->toBe(RegistryOperationStatus::Succeeded)
        ->and($order->fresh()?->status)->toBe(OrderStatus::Completed)
        ->and(Domain::query()->where('name', 'solmu.fi')->sole()->status)->toBe(DomainStatus::Active)
        ->and($worker->registry->has('solmu.fi'))->toBeTrue()
        ->and($job->command)->toBe('domain.create')
        ->and($job->reference)->toBe('solmu.fi')
        ->and($job->status)->toBe(NodeJobStatus::Completed)
        ->and($sent['contacts']['registrant']['registry_data'] ?? null)->toBe(['birth_date' => '1990-01-31'])
        ->and(DB::table('node_jobs')->where('id', $job->id)->value('payload'))->toBeNull()
        ->and(DB::table('node_jobs')->where('id', $job->id)->value('result'))->toBeNull();
});

it("keeps Traficom's contact ID for the registrant and sends it with the next registration", function () {
    $worker = simulatedNode();
    $first = paidFiOrder('eka.fi');
    app(OrderFulfilment::class)->start($first);

    $contact = Contact::query()->where('account_id', $first->account_id)->sole();
    $contact->update(['first_name' => 'Etu', 'last_name' => 'Suku']);
    $handle = ContactRegistryHandle::query()->sole();

    $second = Order::factory()->for($first->account)->create(['status' => OrderStatus::Paid, 'subtotal_cents' => 1500, 'total_cents' => 1500, 'paid_at' => now()]);
    OrderItem::factory()->for($second)->for(Tld::query()->where('name', 'fi')->sole())->create([
        'type' => OrderItemType::Register,
        'domain_name' => 'toka.fi',
        'years' => 1,
        'status' => OrderItemStatus::Pending,
    ]);
    app(OrderFulfilment::class)->start($second);

    $sent = $worker->lastPayload('domain.create')['contacts']['registrant'] ?? [];

    expect($handle->contact_id)->toBe($contact->id)
        ->and($handle->backend)->toBe(RegistryBackend::FiEpp)
        ->and($handle->handle)->toBe('C'.(5000000 + $contact->id))
        ->and($sent['registry_handle'] ?? null)->toBe($handle->handle)
        ->and($sent['first_name'] ?? null)->toBe('Etu')
        ->and($sent['last_name'] ?? null)->toBe('Suku')
        ->and(ContactRegistryHandle::query()->count())->toBe(1);
});

it('fails the order item when Traficom refuses the registration', function () {
    simulatedNode((new FakeBackend)->taken('varattu.fi'));
    $order = paidFiOrder('varattu.fi');

    app(OrderFulfilment::class)->start($order);

    $operation = RegistryOperation::query()->sole();

    expect($operation->status)->toBe(RegistryOperationStatus::Failed)
        ->and($operation->error_code)->toBe(RegistryError::DOMAIN_NOT_AVAILABLE)
        ->and($order->items()->sole()->status)->toBe(OrderItemStatus::Failed);
});

it('retries later without creating a job when node has stopped sending heartbeats', function () {
    simulatedNode();
    $this->travel(6)->minutes();
    $order = paidFiOrder('hiljainen.fi');

    app(OrderFulfilment::class)->start($order);

    expect(RegistryOperation::query()->sole()->status)->toBe(RegistryOperationStatus::Retrying)
        ->and(RegistryOperation::query()->sole()->error_code)->toBe(NodeDispatcher::NODE_OFFLINE)
        ->and(NodeJob::query()->count())->toBe(0);
});

it('parks operations for staff when node works against a different Traficom environment', function () {
    simulatedNode(environment: 'production');
    $order = paidFiOrder('ymparisto.fi');

    app(OrderFulfilment::class)->start($order);

    expect(RegistryOperation::query()->sole()->status)->toBe(RegistryOperationStatus::NeedsHuman)
        ->and(RegistryOperation::query()->sole()->error_code)->toBe(NodeDispatcher::ENVIRONMENT_MISMATCH)
        ->and(NodeJob::query()->count())->toBe(0);
});

it('retries later when node is up but not connected to Traficom', function () {
    simulatedNode()->heartbeat(connected: false)->assertOk();
    $order = paidFiOrder('yhteys.fi');

    app(OrderFulfilment::class)->start($order);

    expect(RegistryOperation::query()->sole()->status)->toBe(RegistryOperationStatus::Retrying)
        ->and(RegistryOperation::query()->sole()->error_code)->toBe(NodeDispatcher::EPP_NOT_CONNECTED)
        ->and(RegistryOperation::query()->sole()->error_message)->toContain('Login refused');
});

it('stops waiting when node does not answer and withdraws the job', function () {
    simulatedNode();
    app()->instance(Sleeper::class, new CallbackSleeper(function (): void {}));
    config(['northname.node_api.operation_timeout_seconds' => 1]);
    $order = paidFiOrder('odotus.fi');

    app(OrderFulfilment::class)->start($order);

    $job = NodeJob::query()->sole();

    expect(RegistryOperation::query()->sole()->status)->toBe(RegistryOperationStatus::Retrying)
        ->and(RegistryOperation::query()->sole()->error_code)->toBe(NodeDispatcher::NODE_TIMEOUT)
        ->and($job->status)->toBe(NodeJobStatus::Expired)
        ->and(DB::table('node_jobs')->where('id', $job->id)->value('payload'))->toBeNull();
});

it('transfers a .fi domain through node without leaving the auth code behind', function () {
    $worker = simulatedNode();
    $domain = Domain::factory()->create([
        'name' => 'siirto.fi',
        'unicode_name' => 'siirto.fi',
        'status' => DomainStatus::PendingPayment,
        'auth_code' => 'Fi-Transfer-Key-7788',
    ]);
    $worker->registry->transferable('siirto.fi', 'Fi-Transfer-Key-7788');
    $order = paidFiOrder('siirto.fi', OrderItemType::Transfer, $domain);

    app(OrderFulfilment::class)->start($order);

    expect(RegistryOperation::query()->sole()->status)->toBe(RegistryOperationStatus::Succeeded)
        ->and($domain->fresh()?->status)->toBe(DomainStatus::TransferPending)
        ->and($worker->lastPayload('domain.transfer')['auth_code'] ?? null)->toBe('Fi-Transfer-Key-7788')
        ->and((string) json_encode(DB::table('node_jobs')->get()))->not->toContain('Fi-Transfer-Key-7788')
        ->and((string) json_encode(DB::table('registry_operations')->get()))->not->toContain('Fi-Transfer-Key-7788');
});

it('reconciles .fi one domain at a time through node, and reads Traficom’s own autorenew (P43)', function () {
    $worker = simulatedNode((new FakeBackend)->withoutAccountListing()->withDomain('oma.fi')->withDomain('itse.fi'));
    $worker->registry->renewsByItself('itse.fi');

    $snapshot = app(FiEppBackend::class)->snapshot(['oma.fi', 'itse.fi', 'poissa.fi'], microtime(true) + 60);

    expect(array_keys($snapshot->found))->toBe(['oma.fi', 'itse.fi'])
        ->and($snapshot->missing)->toBe(['poissa.fi'])
        // Traficom can't list a registrar's domains.
        ->and($snapshot->account)->toBeNull()
        // A .fi domain moves with a transfer key, not a lock.
        ->and($snapshot->found['oma.fi']->reports(DriftField::Lock))->toBeFalse()
        ->and($snapshot->found['oma.fi']->autoRenew)->toBeFalse()
        ->and($snapshot->found['itse.fi']->autoRenew)->toBeTrue()
        ->and(NodeJob::query()->where('command', 'domain.info')->count())->toBe(3);
});

it('fails a .fi reconciliation outright when node is offline, instead of calling every domain missing', function () {
    simulatedNode((new FakeBackend)->withoutAccountListing()->withDomain('oma.fi'));
    $this->travel(6)->minutes();

    expect(fn () => app(FiEppBackend::class)->snapshot(['oma.fi'], microtime(true) + 60))
        ->toThrow(fn (RegistryError $error) => expect($error->errorCode)->toBe(NodeDispatcher::NODE_OFFLINE));

    expect(NodeJob::query()->count())->toBe(0);
});

it('caches .fi availability checks briefly', function () {
    simulatedNode((new FakeBackend)->taken('varattu.fi'));
    $backend = app(FiEppBackend::class);

    $first = $backend->check(['vapaa.fi', 'varattu.fi']);
    $second = $backend->check(['vapaa.fi', 'varattu.fi']);

    expect($first['vapaa.fi']->available)->toBeTrue()
        ->and($first['varattu.fi']->available)->toBeFalse()
        ->and($second['varattu.fi']->available)->toBeFalse()
        ->and(NodeJob::query()->count())->toBe(1)
        ->and(NodeJob::query()->sole()->priority)->toBe(10);
});
