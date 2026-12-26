<?php

use App\Billing\Contracts\RefundsFailedOrderItems;
use App\Enums\DomainStatus;
use App\Enums\OrderItemStatus;
use App\Enums\OrderItemType;
use App\Enums\OrderStatus;
use App\Enums\RegistryBackend;
use App\Enums\RegistryOperationStatus;
use App\Enums\RegistryOperationType;
use App\Jobs\RunRegistryOperation;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\Contact;
use App\Models\Domain;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\RegistryOperation;
use App\Models\Tld;
use App\Orders\OrderFulfilment;
use App\Registry\BackendManager;
use App\Registry\Pipeline\OperationQueue;
use App\Registry\Pipeline\OperationRunner;
use App\Registry\Pipeline\OperationSweeper;
use App\Registry\RegistryError;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;

function fiTld(): Tld
{
    return Tld::query()->where('name', 'fi')->first() ?? Tld::factory()->fi()->create();
}

function paidOrderFor(Account $account): Order
{
    return Order::factory()->for($account)->create([
        'status' => OrderStatus::Paid,
        'subtotal_cents' => 1500,
        'total_cents' => 1500,
        'paid_at' => now(),
    ]);
}

function paidRegisterOrder(string $name, int $years = 1): Order
{
    $account = Account::factory()->create();
    Contact::factory()->for($account)->create(['is_default' => true]);
    $order = paidOrderFor($account);

    OrderItem::factory()->for($order)->for(fiTld())->create([
        'type' => OrderItemType::Register,
        'domain_name' => $name,
        'years' => $years,
        'amount_cents' => 1500,
        'status' => OrderItemStatus::Pending,
    ]);

    return $order;
}

function sweepAfter(int $minutes): void
{
    test()->travel($minutes)->minutes();
    app(OperationSweeper::class)->sweep();
}

beforeEach(function () {
    $this->registry = app(BackendManager::class)->fake();
});

it('runs a paid order end to end on the fake backend', function () {
    $order = paidRegisterOrder('esimerkki.fi', 2);

    app(OrderFulfilment::class)->start($order);

    $item = $order->items()->sole();
    $domain = Domain::query()->where('name', 'esimerkki.fi')->sole();
    $operation = RegistryOperation::query()->sole();

    expect($order->fresh()->status)->toBe(OrderStatus::Completed)
        ->and($item->status)->toBe(OrderItemStatus::Completed)
        ->and($item->domain_id)->toBe($domain->id)
        ->and($domain->account_id)->toBe($order->account_id)
        ->and($domain->status)->toBe(DomainStatus::Active)
        ->and($domain->registry_id)->toStartWith('FAKE-')
        ->and($domain->expires_at?->toDateString())->toBe(now()->addYears(2)->toDateString())
        ->and($domain->contacts()->wherePivot('role', 'registrant')->exists())->toBeTrue()
        ->and($operation->status)->toBe(RegistryOperationStatus::Succeeded)
        ->and($operation->type)->toBe(RegistryOperationType::Register)
        ->and($operation->backend)->toBe(RegistryBackend::FiEpp)
        ->and($operation->attempts)->toBe(1)
        ->and($operation->order_item_id)->toBe($item->id)
        ->and($operation->idempotency_key)->toBe("order_item:{$item->id}:register")
        ->and($operation->response['domain'] ?? null)->toBe('esimerkki.fi')
        ->and($operation->finished_at)->not->toBeNull()
        ->and($this->registry->callCount('register'))->toBe(1);
});

it('fails the item and calls the refund-to-credit hook when the registry refuses', function () {
    $refunds = $this->spy(RefundsFailedOrderItems::class);
    $this->registry->taken('varattu.fi');
    $order = paidRegisterOrder('varattu.fi');

    app(OrderFulfilment::class)->start($order);

    $item = $order->items()->sole();
    $operation = RegistryOperation::query()->sole();

    expect($operation->status)->toBe(RegistryOperationStatus::Failed)
        ->and($operation->error_code)->toBe(RegistryError::DOMAIN_NOT_AVAILABLE)
        ->and($operation->finished_at)->not->toBeNull()
        ->and($item->status)->toBe(OrderItemStatus::Failed)
        ->and(Domain::query()->where('name', 'varattu.fi')->sole()->status)->toBe(DomainStatus::Failed)
        ->and($order->fresh()->status)->toBe(OrderStatus::Failed);

    $refunds->shouldHaveReceived('refundToCredit')
        ->once()
        ->withArgs(fn (OrderItem $refunded, string $reason) => $refunded->is($item) && str_contains($reason, 'not available'));
});

it('refunds a failed item to account credit, with an audit entry', function () {
    $this->registry->failNext('register', RegistryError::permanent(RegistryError::DOMAIN_NOT_AVAILABLE, 'Not available.'));
    $order = paidRegisterOrder('toinen.fi');

    app(OrderFulfilment::class)->start($order);

    $audit = AuditLog::query()->where('event', 'order_item.refunded_to_credit')->sole();

    expect($audit->account_id)->toBe($order->account_id)
        ->and($audit->context['amount_cents'] ?? null)->toBe(1500)
        ->and($audit->context['order'] ?? null)->toBe($order->uuid)
        ->and($order->account->creditBalanceCents())->toBe(1500);
});

it('retries a temporary error with backoff and succeeds on a later run', function () {
    $this->registry->failNext('register', RegistryError::retryable(RegistryError::CONNECTION_FAILED, 'Connection timed out.'));
    $order = paidRegisterOrder('uudestaan.fi');

    app(OrderFulfilment::class)->start($order);
    $operation = RegistryOperation::query()->sole();

    expect($operation->status)->toBe(RegistryOperationStatus::Retrying)
        ->and($operation->attempts)->toBe(1)
        ->and($operation->error_code)->toBe(RegistryError::CONNECTION_FAILED)
        ->and($operation->available_at?->isFuture())->toBeTrue()
        ->and($order->items()->sole()->status)->toBe(OrderItemStatus::Provisioning)
        ->and($order->fresh()->status)->toBe(OrderStatus::Provisioning);

    app(OperationSweeper::class)->sweep();
    expect($operation->fresh()->attempts)->toBe(1);

    sweepAfter(6);

    expect($operation->fresh()->status)->toBe(RegistryOperationStatus::Succeeded)
        ->and($operation->fresh()->attempts)->toBe(2)
        ->and($operation->fresh()->error_code)->toBeNull()
        ->and($order->fresh()->status)->toBe(OrderStatus::Completed);
});

it('does not register twice when an earlier attempt got through but its answer was lost', function () {
    $this->registry->failNext('register', RegistryError::retryable(RegistryError::CONNECTION_FAILED, 'Read timed out.'), afterAction: true);
    $order = paidRegisterOrder('kadonnut.fi');

    app(OrderFulfilment::class)->start($order);
    sweepAfter(6);

    expect(RegistryOperation::query()->sole()->status)->toBe(RegistryOperationStatus::Succeeded)
        ->and($this->registry->callCount('register'))->toBe(1)
        ->and(Domain::query()->where('name', 'kadonnut.fi')->sole()->status)->toBe(DomainStatus::Active)
        ->and($order->fresh()->status)->toBe(OrderStatus::Completed);
});

it('does not renew twice when the answer to a renewal was lost', function () {
    $account = Account::factory()->create();
    $expiry = CarbonImmutable::now()->addMonth()->startOfDay();
    $this->registry->withDomain('uusi.fi', $expiry);
    $domain = Domain::factory()->for($account)->for(fiTld())->create(['name' => 'uusi.fi', 'unicode_name' => 'uusi.fi', 'expires_at' => $expiry]);
    $order = paidOrderFor($account);
    OrderItem::factory()->for($order)->for(fiTld())->create([
        'type' => OrderItemType::Renew,
        'domain_id' => $domain->id,
        'domain_name' => 'uusi.fi',
        'years' => 1,
    ]);
    $this->registry->failNext('renew', RegistryError::retryable(RegistryError::CONNECTION_FAILED, 'Read timed out.'), afterAction: true);

    app(OrderFulfilment::class)->start($order);
    sweepAfter(6);

    expect($this->registry->callCount('renew'))->toBe(1)
        ->and($domain->fresh()->expires_at?->toDateString())->toBe($expiry->addYear()->toDateString())
        ->and($order->items()->sole()->status)->toBe(OrderItemStatus::Completed)
        ->and($order->fresh()->status)->toBe(OrderStatus::Completed);
});

it('runs an operation only once when its job is delivered twice', function () {
    $order = paidRegisterOrder('kahdesti.fi');

    app(OrderFulfilment::class)->start($order);
    $operation = RegistryOperation::query()->sole();

    app(OperationRunner::class)->run($operation->id);
    (new RunRegistryOperation($operation->id))->handle(app(OperationRunner::class));

    expect($this->registry->callCount('register'))->toBe(1)
        ->and($operation->fresh()->attempts)->toBe(1);
});

it('queues the same order item action only once', function () {
    Queue::fake();
    $item = OrderItem::factory()->create();
    $queue = app(OperationQueue::class);

    $first = $queue->queue(RegistryBackend::Dynadot, RegistryOperationType::Register, ['years' => 1], null, $item, "order_item:{$item->id}:register");
    $second = $queue->queue(RegistryBackend::Dynadot, RegistryOperationType::Register, ['years' => 1], null, $item, "order_item:{$item->id}:register");

    expect($second->is($first))->toBeTrue()
        ->and(RegistryOperation::query()->count())->toBe(1);

    Queue::assertPushed(RunRegistryOperation::class, 1);
});

it('hands the operation to staff after the last retry, without a refund', function () {
    $refunds = $this->spy(RefundsFailedOrderItems::class);
    foreach (range(1, OperationRunner::MAX_ATTEMPTS) as $attempt) {
        $this->registry->failNext('register', RegistryError::retryable(RegistryError::CONNECTION_FAILED, 'Registry down.'));
    }
    $order = paidRegisterOrder('katko.fi');

    app(OrderFulfilment::class)->start($order);
    foreach (range(2, OperationRunner::MAX_ATTEMPTS) as $attempt) {
        sweepAfter(180);
    }

    $operation = RegistryOperation::query()->sole();

    expect($operation->status)->toBe(RegistryOperationStatus::NeedsHuman)
        ->and($operation->attempts)->toBe(OperationRunner::MAX_ATTEMPTS)
        ->and($operation->error_message)->toContain('Gave up after '.OperationRunner::MAX_ATTEMPTS.' attempts')
        ->and($order->items()->sole()->status)->toBe(OrderItemStatus::Provisioning);

    $refunds->shouldNotHaveReceived('refundToCredit');
});

it('recovers an operation whose worker stopped mid-call', function () {
    Queue::fake();
    $operation = RegistryOperation::factory()->for(Domain::factory())->create([
        'type' => RegistryOperationType::Info,
        'status' => RegistryOperationStatus::Running,
        'attempts' => 1,
        'started_at' => now()->subMinutes(20),
    ]);

    $result = app(OperationSweeper::class)->sweep();

    expect($result['recovered'])->toBe(1)
        ->and($operation->fresh()->status)->toBe(RegistryOperationStatus::Retrying)
        ->and($operation->fresh()->error_code)->toBe('worker_lost');

    Queue::assertPushed(RunRegistryOperation::class, fn (RunRegistryOperation $job) => $job->operationId === $operation->id);
});

it('waits for staff when no adapter is installed for the backend', function () {
    app()->instance(BackendManager::class, new BackendManager(app()));
    $order = paidRegisterOrder('odottaa.fi');

    app(OrderFulfilment::class)->start($order);

    $operation = RegistryOperation::query()->sole();

    expect($operation->status)->toBe(RegistryOperationStatus::NeedsHuman)
        ->and($operation->error_code)->toBe(RegistryError::BACKEND_NOT_AVAILABLE)
        ->and($order->items()->sole()->status)->toBe(OrderItemStatus::Provisioning);
});

it('transfers with the stored auth code without writing it to the operation, then completes', function () {
    $account = Account::factory()->create();
    Contact::factory()->for($account)->create(['is_default' => true]);
    $domain = Domain::factory()->for($account)->for(fiTld())->create([
        'name' => 'siirto.fi',
        'unicode_name' => 'siirto.fi',
        'status' => DomainStatus::PendingPayment,
        'auth_code' => 'Xfer-Code-9f8e7d',
        'expires_at' => null,
    ]);
    $this->registry->transferable('siirto.fi', 'Xfer-Code-9f8e7d');
    $order = paidOrderFor($account);
    $item = OrderItem::factory()->for($order)->for(fiTld())->create([
        'type' => OrderItemType::Transfer,
        'domain_id' => $domain->id,
        'domain_name' => 'siirto.fi',
    ]);

    app(OrderFulfilment::class)->start($order);

    expect(RegistryOperation::query()->sole()->status)->toBe(RegistryOperationStatus::Succeeded)
        ->and($domain->fresh()->status)->toBe(DomainStatus::TransferPending)
        ->and($item->fresh()->status)->toBe(OrderItemStatus::Provisioning)
        ->and((string) json_encode(DB::table('registry_operations')->get()))->not->toContain('Xfer-Code-9f8e7d');

    $this->registry->completeTransfer('siirto.fi');
    $status = app(OperationQueue::class)->queue(RegistryBackend::FiEpp, RegistryOperationType::TransferStatus, [], $domain, $item);

    expect($status->fresh()->status)->toBe(RegistryOperationStatus::Succeeded)
        ->and($domain->fresh()->status)->toBe(DomainStatus::Active)
        ->and($domain->fresh()->expires_at)->not->toBeNull()
        ->and($item->fresh()->status)->toBe(OrderItemStatus::Completed)
        ->and($order->fresh()->status)->toBe(OrderStatus::Completed);
});

it('fails and refunds a transfer the registry rejects with a wrong auth code', function () {
    $refunds = $this->spy(RefundsFailedOrderItems::class);
    $account = Account::factory()->create();
    $domain = Domain::factory()->for($account)->for(fiTld())->create([
        'name' => 'vaarakoodi.fi',
        'unicode_name' => 'vaarakoodi.fi',
        'status' => DomainStatus::PendingPayment,
        'auth_code' => 'Wrong-Code',
    ]);
    $this->registry->transferable('vaarakoodi.fi', 'Right-Code');
    $order = paidOrderFor($account);
    OrderItem::factory()->for($order)->for(fiTld())->create(['type' => OrderItemType::Transfer, 'domain_id' => $domain->id]);

    app(OrderFulfilment::class)->start($order);

    expect(RegistryOperation::query()->sole()->error_code)->toBe(RegistryError::AUTH_CODE_INVALID)
        ->and($domain->fresh()->status)->toBe(DomainStatus::Failed)
        ->and($order->fresh()->status)->toBe(OrderStatus::Failed);

    $refunds->shouldHaveReceived('refundToCredit')->once();
});

it('stores a fetched auth code encrypted on the domain, never in the operation', function () {
    $domain = Domain::factory()->create(['name' => 'koodi.fi', 'unicode_name' => 'koodi.fi']);
    $this->registry->withDomain('koodi.fi', authCode: 'Fetched-Auth-5566');

    app(OperationQueue::class)->queue(RegistryBackend::FiEpp, RegistryOperationType::AuthCode, [], $domain);

    expect($domain->fresh()->auth_code)->toBe('Fetched-Auth-5566')
        ->and((string) DB::table('domains')->where('id', $domain->id)->value('auth_code'))->not->toContain('Fetched-Auth-5566')
        ->and((string) json_encode(DB::table('registry_operations')->get()))->not->toContain('Fetched-Auth-5566');
});

it('applies nameserver, lock and DS changes to the domain after the registry accepts them', function () {
    $domain = Domain::factory()->create(['name' => 'muutos.fi', 'unicode_name' => 'muutos.fi', 'transfer_lock' => false]);
    $this->registry->withDomain('muutos.fi');
    $queue = app(OperationQueue::class);
    $ds = ['key_tag' => 10768, 'algorithm' => 13, 'digest_type' => 2, 'digest' => str_repeat('ca', 32)];

    $queue->queue(RegistryBackend::FiEpp, RegistryOperationType::SetNameservers, ['nameservers' => [
        ['hostname' => 'ns1.muutos.fi', 'addresses' => ['192.0.34.125', '2620:0:2d0:125::1']],
        'ns2.northname.example',
    ]], $domain);
    $queue->queue(RegistryBackend::FiEpp, RegistryOperationType::SetLock, ['locked' => true], $domain);
    $queue->queue(RegistryBackend::FiEpp, RegistryOperationType::AddDs, ['ds' => $ds], $domain);

    $nameservers = $domain->nameservers()->get();

    expect(RegistryOperation::query()->where('status', '!=', RegistryOperationStatus::Succeeded->value)->count())->toBe(0)
        ->and($nameservers->pluck('hostname')->all())->toBe(['ns1.muutos.fi', 'ns2.northname.example'])
        ->and($nameservers->first()?->ipv4)->toBe('192.0.34.125')
        ->and($nameservers->first()?->ipv6)->toBe('2620:0:2d0:125::1')
        ->and($domain->fresh()->transfer_lock)->toBeTrue()
        ->and($domain->dsRecords()->count())->toBe(1);

    $queue->queue(RegistryBackend::FiEpp, RegistryOperationType::RemoveDs, ['ds' => $ds], $domain);

    expect($domain->dsRecords()->count())->toBe(0);
});

it('fails an operation with a malformed request instead of retrying it', function () {
    $domain = Domain::factory()->create(['name' => 'rikki.fi', 'unicode_name' => 'rikki.fi']);
    $this->registry->withDomain('rikki.fi');

    $operation = app(OperationQueue::class)->queue(RegistryBackend::FiEpp, RegistryOperationType::SetLock, ['locked' => 'yes'], $domain);

    expect($operation->fresh()->status)->toBe(RegistryOperationStatus::Failed)
        ->and($operation->fresh()->error_code)->toBe(RegistryError::INVALID_REQUEST)
        ->and($this->registry->callCount('setLock'))->toBe(0);
});
