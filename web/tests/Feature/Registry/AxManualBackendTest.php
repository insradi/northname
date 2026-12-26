<?php

use App\Enums\AccountRole;
use App\Enums\AxTaskStatus;
use App\Enums\DomainStatus;
use App\Enums\DriftField;
use App\Enums\OrderItemStatus;
use App\Enums\OrderItemType;
use App\Enums\OrderStatus;
use App\Enums\RegistryBackend;
use App\Enums\RegistryOperationStatus;
use App\Enums\RegistryOperationType;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\AxTask;
use App\Models\Contact;
use App\Models\Domain;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\RegistryOperation;
use App\Models\Tld;
use App\Models\User;
use App\Notifications\DomainReady;
use App\Notifications\DomainRequestFailed;
use App\Notifications\OrderFinished;
use App\Orders\OrderFulfilment;
use App\Registry\Ax\AxManualBackend;
use App\Registry\Ax\AxReminders;
use App\Registry\Ax\AxTaskCompletion;
use App\Registry\Ax\AxTaskInstructions;
use App\Registry\Pipeline\OperationControl;
use App\Registry\Pipeline\OperationQueue;
use App\Registry\Pipeline\TransferPoller;
use App\Registry\RegistryError;
use App\Settings\Groups\RegistrySettings;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Notification;

/**
 * A customer account with one signed-up user, a default contact and the .ax ending.
 *
 * @return array{0: Account, 1: User, 2: Tld}
 */
function axCustomer(): array
{
    $account = Account::factory()->create();
    $user = User::factory()->create();
    $account->users()->attach($user->id, ['role' => AccountRole::Owner->value]);
    Contact::factory()->for($account)->create([
        'is_default' => true,
        'first_name' => 'Testi',
        'last_name' => 'Henkilo',
        'city' => 'Mariehamn',
        'country_code' => 'AX',
    ]);

    return [$account, $user, Tld::factory()->ax()->create()];
}

it('asks whois whether an .ax name is free', function () {
    fakeAxWhois(['kuuluisa.ax' => 'registered-elsewhere']);

    $results = app(AxManualBackend::class)->check(['vapaa.ax', 'kuuluisa.ax']);

    expect($results['vapaa.ax']->available)->toBeTrue()
        ->and($results['kuuluisa.ax']->available)->toBeFalse();
});

it('leaves .ax unanswered when whois is down, instead of calling names free', function () {
    fakeAxWhois()->breaks();

    expect(app(AxManualBackend::class)->check(['vapaa.ax']))->toBe([]);
});

it('reads the registry facts of our own .ax domain from whois', function () {
    fakeAxWhois(['kauppa.ax' => 'registered-ours']);

    $info = app(AxManualBackend::class)->info('kauppa.ax');

    expect($info->expiresAt?->toDateString())->toBe('2029-09-16')
        ->and($info->createdAt?->toDateString())->toBe('2026-09-16')
        ->and($info->transferLocked)->toBeTrue()
        ->and(array_map(fn ($nameserver) => $nameserver->hostname, $info->nameservers))
        ->toBe(['ns1.northname.example', 'ns2.northname.example']);
});

it('counts a domain at another registrar as not ours', function (string $name, string $fixture) {
    fakeAxWhois([$name => $fixture]);

    expect(fn () => app(AxManualBackend::class)->info($name))
        ->toThrow(fn (RegistryError $error) => expect($error->isNotFound())->toBeTrue());
})->with([
    'someone else holds it' => ['kuuluisa.ax', 'registered-elsewhere'],
    'nobody holds it' => ['vapaa.ax', 'not-found'],
]);

it('reconciles .ax from whois: ours, not ours with the reason, and unreadable when whois is down (P43)', function () {
    fakeAxWhois(['kauppa.ax' => 'registered-ours', 'kuuluisa.ax' => 'registered-elsewhere']);

    $snapshot = app(AxManualBackend::class)->snapshot(['kauppa.ax', 'kuuluisa.ax', 'vapaa.ax'], microtime(true) + 30);

    expect(array_keys($snapshot->found))->toBe(['kauppa.ax'])
        ->and($snapshot->found['kauppa.ax']->info->expiresAt?->toDateString())->toBe('2029-09-16')
        ->and($snapshot->found['kauppa.ax']->reports(DriftField::Nameservers))->toBeTrue()
        // whois shows no DS records, so they are not compared.
        ->and($snapshot->found['kauppa.ax']->reports(DriftField::Ds))->toBeFalse()
        ->and($snapshot->missing)->toBe(['kuuluisa.ax', 'vapaa.ax'])
        ->and($snapshot->notes['kuuluisa.ax'])->toContain('registrar')
        ->and($snapshot->notes['vapaa.ax'])->toContain('not registered')
        // whois has no list of a registrar's domains.
        ->and($snapshot->account)->toBeNull();

    // whois.ax down says nothing about the domains: unreadable, never missing.
    Cache::flush();
    fakeAxWhois()->breaks();

    $down = app(AxManualBackend::class)->snapshot(['kauppa.ax'], microtime(true) + 30);

    expect($down->missing)->toBe([])
        ->and(array_keys($down->unreadable))->toBe(['kauppa.ax']);
});

it('turns a paid .ax registration into a task, and finishes it when staff report the result', function () {
    fakeAxWhois();
    Notification::fake();
    [$account, $user, $tld] = axCustomer();
    $staff = User::factory()->staff()->create();

    $order = Order::factory()->for($account)->create(['user_id' => $user->id, 'status' => OrderStatus::Paid, 'subtotal_cents' => 2599, 'total_cents' => 2599, 'paid_at' => now()]);
    OrderItem::factory()->for($order)->for($tld)->create([
        'type' => OrderItemType::Register,
        'domain_name' => 'kauppa.ax',
        'years' => 3,
        'status' => OrderItemStatus::Pending,
    ]);

    app(OrderFulfilment::class)->start($order);

    $operation = RegistryOperation::query()->sole();
    $task = AxTask::query()->sole();
    $instructions = app(AxTaskInstructions::class);

    expect($operation->status)->toBe(RegistryOperationStatus::Waiting)
        ->and($operation->error_message)->toContain('portal.whois.ax')
        ->and($task->status)->toBe(AxTaskStatus::Open)
        ->and($task->due_at?->isFuture())->toBeTrue()
        ->and($instructions->title($task))->toBe('Register kauppa.ax for 3 year(s)')
        ->and($instructions->needs($task))->toBe(AxTaskInstructions::NEEDS_EXPIRY)
        ->and($instructions->data($task)['Holder'])->toContain('Testi Henkilo')
        ->and($instructions->data($task)['Years'])->toBe('3')
        ->and(implode(' ', $instructions->steps($task)))->toContain('holder details')
        ->and(Domain::query()->where('name', 'kauppa.ax')->sole()->status)->toBe(DomainStatus::Provisioning);

    app(AxTaskCompletion::class)->done($task, $staff, ['expires_at' => '2029-09-16', 'note' => 'Paid from the registry account.']);

    $domain = Domain::query()->where('name', 'kauppa.ax')->sole();

    expect($operation->fresh()?->status)->toBe(RegistryOperationStatus::Succeeded)
        ->and($task->fresh()?->status)->toBe(AxTaskStatus::Done)
        ->and($domain->status)->toBe(DomainStatus::Active)
        ->and($domain->expires_at?->toDateString())->toBe('2029-09-16')
        ->and($order->fresh()?->status)->toBe(OrderStatus::Completed)
        ->and(AuditLog::query()->where('event', 'ax_task.done')->count())->toBe(1);

    // The order's own email says that it is done (P66), instead of one for the domain and another for the order.
    Notification::assertSentTo($user, OrderFinished::class);
    Notification::assertNotSentTo($user, DomainReady::class);
});

it('renews an .ax domain through the queue, telling staff the dates', function () {
    fakeAxWhois();
    Notification::fake();
    [$account, $user, $tld] = axCustomer();
    $staff = User::factory()->staff()->create();
    $domain = Domain::factory()->for($account)->for($tld)->create([
        'name' => 'kauppa.ax',
        'unicode_name' => 'kauppa.ax',
        'expires_at' => '2026-09-16',
    ]);

    $order = Order::factory()->for($account)->create(['status' => OrderStatus::Paid, 'total_cents' => 2599, 'paid_at' => now()]);
    OrderItem::factory()->for($order)->for($tld)->for($domain)->create([
        'type' => OrderItemType::Renew,
        'domain_name' => 'kauppa.ax',
        'years' => 3,
        'status' => OrderItemStatus::Pending,
    ]);

    app(OrderFulfilment::class)->start($order);

    $task = AxTask::query()->sole();
    $data = app(AxTaskInstructions::class)->data($task);

    expect($data['Expires now'])->toBe('2026-09-16')
        ->and($data['Should expire after the renewal'])->toBe('2029-09-16');

    app(AxTaskCompletion::class)->done($task, $staff, ['expires_at' => '2029-09-16']);

    expect($domain->fresh()?->expires_at?->toDateString())->toBe('2029-09-16')
        ->and(RegistryOperation::query()->sole()->status)->toBe(RegistryOperationStatus::Succeeded)
        ->and($order->fresh()?->status)->toBe(OrderStatus::Completed);

    // Nobody placed this order, as when a domain renews by itself, so the domain has an email of its own.
    Notification::assertSentTo($user, DomainReady::class);
    Notification::assertNotSentTo($user, OrderFinished::class);
});

it('transfers an .ax domain through the queue', function () {
    fakeAxWhois();
    [$account, $user, $tld] = axCustomer();
    $staff = User::factory()->staff()->create();
    $domain = Domain::factory()->for($account)->for($tld)->create([
        'name' => 'siirto.ax',
        'unicode_name' => 'siirto.ax',
        'status' => DomainStatus::PendingPayment,
        'auth_code' => 'ax-transfer-key',
    ]);

    $order = Order::factory()->for($account)->create(['status' => OrderStatus::Paid, 'total_cents' => 2599, 'paid_at' => now()]);
    OrderItem::factory()->for($order)->for($tld)->for($domain)->create([
        'type' => OrderItemType::Transfer,
        'domain_name' => 'siirto.ax',
        'years' => 1,
        'status' => OrderItemStatus::Pending,
    ]);

    app(OrderFulfilment::class)->start($order);

    $task = AxTask::query()->sole();

    // The key itself is never in the instructions: it is shown once, by an audited action.
    expect(app(AxTaskInstructions::class)->data($task)['Transfer key'])->not->toContain('ax-transfer-key');

    app(AxTaskCompletion::class)->done($task, $staff, ['expires_at' => '2027-09-16']);

    expect($domain->fresh()?->status)->toBe(DomainStatus::Active)
        ->and($domain->fresh()?->expires_at?->toDateString())->toBe('2027-09-16')
        ->and(OrderItem::query()->sole()->status)->toBe(OrderItemStatus::Completed);
});

it('fails the order item and tells the customer when the work cannot be done', function () {
    fakeAxWhois();
    Notification::fake();
    [$account, $user, $tld] = axCustomer();
    $staff = User::factory()->staff()->create();

    $order = Order::factory()->for($account)->create(['status' => OrderStatus::Paid, 'total_cents' => 2599, 'paid_at' => now()]);
    OrderItem::factory()->for($order)->for($tld)->create([
        'type' => OrderItemType::Register,
        'domain_name' => 'kauppa.ax',
        'years' => 1,
        'status' => OrderItemStatus::Pending,
    ]);

    app(OrderFulfilment::class)->start($order);

    app(AxTaskCompletion::class)->failed(AxTask::query()->sole(), $staff, 'The registry wants an Åland address for the holder.');

    expect(RegistryOperation::query()->sole()->status)->toBe(RegistryOperationStatus::Failed)
        ->and(AxTask::query()->sole()->status)->toBe(AxTaskStatus::Failed)
        ->and(OrderItem::query()->sole()->status)->toBe(OrderItemStatus::Failed)
        ->and(Domain::query()->where('name', 'kauppa.ax')->sole()->status)->toBe(DomainStatus::Failed);

    Notification::assertSentTo($user, DomainRequestFailed::class);
});

it('keeps one task however often the operation runs again', function () {
    fakeAxWhois();
    [$account, $user, $tld] = axCustomer();
    $staff = User::factory()->staff()->create();
    $domain = Domain::factory()->for($account)->for($tld)->create(['name' => 'kauppa.ax', 'unicode_name' => 'kauppa.ax']);

    $operation = app(OperationQueue::class)->queue(
        RegistryBackend::AxManual,
        RegistryOperationType::SetLock,
        ['domain' => 'kauppa.ax', 'locked' => true],
        $domain,
    );

    app(OperationControl::class)->retry($operation, $staff);

    expect(AxTask::query()->count())->toBe(1)
        ->and($operation->fresh()?->status)->toBe(RegistryOperationStatus::Waiting)
        ->and($operation->fresh()?->attempts)->toBe(2);
});

it('closes the task when staff cancel the operation instead', function () {
    fakeAxWhois();
    [$account, $user, $tld] = axCustomer();
    $staff = User::factory()->staff()->create();
    $domain = Domain::factory()->for($account)->for($tld)->create(['name' => 'kauppa.ax', 'unicode_name' => 'kauppa.ax']);

    $operation = app(OperationQueue::class)->queue(
        RegistryBackend::AxManual,
        RegistryOperationType::SetNameservers,
        ['domain' => 'kauppa.ax', 'nameservers' => [['hostname' => 'ns1.northname.example', 'addresses' => []]]],
        $domain,
    );

    app(OperationControl::class)->cancel($operation, $staff, 'The customer changed their mind.');

    expect(AxTask::query()->sole()->status)->toBe(AxTaskStatus::Failed)
        ->and(AxTask::query()->sole()->completed_at)->not->toBeNull();
});

it('sees an .ax transfer arrive in whois without making a task', function () {
    fakeAxWhois(['kauppa.ax' => 'registered-ours']);
    [$account, $user, $tld] = axCustomer();
    $domain = Domain::factory()->for($account)->for($tld)->create([
        'name' => 'kauppa.ax',
        'unicode_name' => 'kauppa.ax',
        'status' => DomainStatus::TransferPending,
    ]);

    $result = app(TransferPoller::class)->poll();

    expect($result['checked'])->toBe(1)
        ->and(AxTask::query()->count())->toBe(0)
        ->and($domain->fresh()?->status)->toBe(DomainStatus::Active)
        ->and($domain->fresh()?->expires_at?->toDateString())->toBe('2029-09-16');
});

it('stores a transfer key staff fetched by hand, without keeping it on the task', function () {
    fakeAxWhois();
    [$account, $user, $tld] = axCustomer();
    $staff = User::factory()->staff()->create();
    $domain = Domain::factory()->for($account)->for($tld)->create(['name' => 'kauppa.ax', 'unicode_name' => 'kauppa.ax']);

    app(OperationQueue::class)->queue(RegistryBackend::AxManual, RegistryOperationType::AuthCode, ['domain' => 'kauppa.ax'], $domain);

    $task = AxTask::query()->sole();
    app(AxTaskCompletion::class)->done($task, $staff, ['auth_code' => 'SECRET-ax-key']);

    expect($domain->fresh()?->getAttribute('auth_code'))->toBe('SECRET-ax-key')
        ->and((string) json_encode($task->fresh()?->result))->not->toContain('SECRET-ax-key')
        ->and(RegistryOperation::query()->sole()->response)->toBe(['auth_code' => 'stored encrypted on the domain']);
});

it('reminds staff about a task that has been waiting too long, and repeats later', function () {
    fakeAxWhois();
    [$account, $user, $tld] = axCustomer();
    $staff = User::factory()->staff()->create();
    $domain = Domain::factory()->for($account)->for($tld)->create(['name' => 'kauppa.ax', 'unicode_name' => 'kauppa.ax']);

    app(OperationQueue::class)->queue(RegistryBackend::AxManual, RegistryOperationType::SetLock, ['domain' => 'kauppa.ax', 'locked' => true], $domain);

    expect(app(AxReminders::class)->run())->toBe(['overdue' => 0, 'reminded' => 0]);

    $this->travel(app(RegistrySettings::class)->axTaskDueHours() + 1)->hours();

    expect(app(AxReminders::class)->run()['reminded'])->toBe(1)
        ->and(app(AxReminders::class)->run()['reminded'])->toBe(0)
        ->and($staff->notifications()->count())->toBe(1);

    $this->travel(config()->integer('northname.ax.reminder_every_hours') + 1)->hours();

    expect(app(AxReminders::class)->run()['reminded'])->toBe(1)
        ->and($staff->notifications()->count())->toBe(2);
});
