<?php

use App\Enums\AccountRole;
use App\Enums\AxTaskStatus;
use App\Enums\DomainStatus;
use App\Enums\OrderItemStatus;
use App\Enums\OrderStatus;
use App\Enums\RegistryBackend;
use App\Enums\RegistryOperationStatus;
use App\Enums\RegistryOperationType;
use App\Filament\Resources\AxTasks\Pages\ViewAxTask;
use App\Models\AuditLog;
use App\Models\AxTask;
use App\Models\Contact;
use App\Models\Domain;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Tld;
use App\Models\User;
use App\Orders\OrderFulfilment;
use App\Registry\Pipeline\OperationQueue;
use Filament\Facades\Filament;
use Livewire\Livewire;

/**
 * A paid .ax registration waiting in the queue, with its domain, contact and order.
 */
function axRegistrationTask(): AxTask
{
    $tld = Tld::factory()->ax()->create();
    $order = Order::factory()->create(['status' => OrderStatus::Paid, 'subtotal_cents' => 2599, 'total_cents' => 2599, 'paid_at' => now()]);
    $order->account->users()->attach(User::factory()->create()->id, ['role' => AccountRole::Owner->value]);
    Contact::factory()->for($order->account)->create(['is_default' => true, 'first_name' => 'Testi', 'last_name' => 'Henkilo']);
    OrderItem::factory()->for($order)->for($tld)->create([
        'domain_name' => 'kauppa.ax',
        'years' => 1,
        'status' => OrderItemStatus::Pending,
    ]);

    app(OrderFulfilment::class)->start($order);

    return AxTask::query()->sole();
}

beforeEach(function () {
    fakeAxWhois();
    $this->staff = User::factory()->staff()->withAppAuthentication()->create();
    $this->actingAs($this->staff);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
});

it('lists the work waiting at the registry', function () {
    axRegistrationTask();

    $this->get('/admin/ax-tasks')->assertOk()->assertSee('kauppa.ax');
});

it('shows a person the steps and the data to enter', function () {
    $task = axRegistrationTask();

    $this->get('/admin/ax-tasks/'.$task->getRouteKey())
        ->assertOk()
        ->assertSee('portal.whois.ax')
        ->assertSee('Testi Henkilo');
});

it('lets staff take a task', function () {
    $task = axRegistrationTask();

    Livewire::test(ViewAxTask::class, ['record' => $task->getRouteKey()])
        ->callAction('take')
        ->assertNotified();

    expect($task->fresh()?->status)->toBe(AxTaskStatus::InProgress)
        ->and($task->fresh()?->assignee?->id)->toBe($this->staff->id);
});

it('finishes the operation when staff report the registration done', function () {
    $task = axRegistrationTask();

    Livewire::test(ViewAxTask::class, ['record' => $task->getRouteKey()])
        ->callAction('done', data: ['expires_at' => '2027-09-16', 'registry_id' => 'AX-123', 'note' => ''])
        ->assertHasNoActionErrors()
        ->assertNotified();

    $domain = Domain::query()->where('name', 'kauppa.ax')->sole();

    expect($task->fresh()?->status)->toBe(AxTaskStatus::Done)
        ->and($task->registryOperation?->fresh()?->status)->toBe(RegistryOperationStatus::Succeeded)
        ->and($domain->status)->toBe(DomainStatus::Active)
        ->and($domain->expires_at?->toDateString())->toBe('2027-09-16')
        ->and($domain->registry_id)->toBe('AX-123')
        ->and(AuditLog::query()->where('event', 'ax_task.done')->exists())->toBeTrue();
});

it('needs the expiry date before it accepts a registration as done', function () {
    $task = axRegistrationTask();

    Livewire::test(ViewAxTask::class, ['record' => $task->getRouteKey()])
        ->callAction('done', data: ['expires_at' => null])
        ->assertHasActionErrors(['expires_at' => 'required']);

    expect($task->fresh()?->status)->toBe(AxTaskStatus::Open);
});

it('needs a reason before it accepts that the work could not be done', function () {
    $task = axRegistrationTask();

    Livewire::test(ViewAxTask::class, ['record' => $task->getRouteKey()])
        ->callAction('failed', data: ['reason' => ''])
        ->assertHasActionErrors(['reason' => 'required']);

    expect($task->fresh()?->status)->toBe(AxTaskStatus::Open);
});

it('offers nothing to do on a task that is already reported', function () {
    $task = axRegistrationTask();

    Livewire::test(ViewAxTask::class, ['record' => $task->getRouteKey()])
        ->callAction('done', data: ['expires_at' => '2027-09-16'])
        ->assertNotified();

    Livewire::test(ViewAxTask::class, ['record' => $task->getRouteKey()])
        ->assertActionHidden('done')
        ->assertActionHidden('failed')
        ->assertActionHidden('take');
});

it('offers no transfer key on work that is not a transfer', function () {
    $task = axRegistrationTask();

    Livewire::test(ViewAxTask::class, ['record' => $task->getRouteKey()])
        ->assertActionHidden('showAuthCode');
});

it('offers the transfer key only on a transfer task, and writes down who looked', function () {
    $tld = Tld::factory()->ax()->create();
    $order = Order::factory()->create(['status' => OrderStatus::Paid, 'total_cents' => 2599, 'paid_at' => now()]);
    $domain = Domain::factory()->for($order->account)->for($tld)->create([
        'name' => 'siirto.ax',
        'unicode_name' => 'siirto.ax',
        'auth_code' => 'ax-transfer-key',
    ]);

    app(OperationQueue::class)->queue(
        RegistryBackend::AxManual,
        RegistryOperationType::Transfer,
        ['domain' => 'siirto.ax', 'years' => 1],
        $domain,
    );

    Livewire::test(ViewAxTask::class, ['record' => AxTask::query()->sole()->getRouteKey()])
        ->assertActionVisible('showAuthCode')
        ->mountAction('showAuthCode');

    $audit = AuditLog::query()->where('event', 'domain.auth_code_shown')->sole();

    expect($audit->user_id)->toBe($this->staff->id)
        ->and($audit->context['domain'] ?? null)->toBe('siirto.ax');
});
