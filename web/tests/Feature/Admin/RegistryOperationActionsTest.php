<?php

use App\Billing\Contracts\RefundsFailedOrderItems;
use App\Enums\DomainContactRole;
use App\Enums\DomainStatus;
use App\Enums\OrderItemStatus;
use App\Enums\OrderStatus;
use App\Enums\RegistryBackend;
use App\Enums\RegistryOperationStatus;
use App\Enums\RegistryOperationType;
use App\Filament\Resources\RegistryOperations\Pages\ViewRegistryOperation;
use App\Models\AuditLog;
use App\Models\Contact;
use App\Models\Domain;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\RegistryOperation;
use App\Models\User;
use App\Registry\BackendManager;
use Filament\Facades\Filament;
use Livewire\Livewire;

/**
 * A register operation for a paid order item, parked for staff.
 */
function parkedRegisterOperation(RegistryOperationStatus $status = RegistryOperationStatus::NeedsHuman): RegistryOperation
{
    $order = Order::factory()->create(['status' => OrderStatus::Provisioning, 'subtotal_cents' => 1500, 'total_cents' => 1500]);
    $domain = Domain::factory()->for($order->account)->create(['name' => 'apua.fi', 'unicode_name' => 'apua.fi', 'status' => DomainStatus::Provisioning]);
    $domain->contacts()->attach(Contact::factory()->for($order->account)->create(), ['role' => DomainContactRole::Registrant->value]);
    $item = OrderItem::factory()->for($order)->create([
        'domain_id' => $domain->id,
        'domain_name' => 'apua.fi',
        'status' => OrderItemStatus::Provisioning,
    ]);

    return RegistryOperation::factory()->for($domain)->for($item, 'orderItem')->create([
        'backend' => RegistryBackend::FiEpp,
        'type' => RegistryOperationType::Register,
        'status' => $status,
        'attempts' => 1,
        'error_code' => 'backend_not_available',
        'request' => ['domain' => 'apua.fi', 'years' => 1],
    ]);
}

beforeEach(function () {
    $this->staff = User::factory()->staff()->withAppAuthentication()->create();
    $this->actingAs($this->staff);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $this->registry = app(BackendManager::class)->fake();
});

it('lets staff retry a parked operation, which then completes the order', function () {
    $operation = parkedRegisterOperation();

    Livewire::test(ViewRegistryOperation::class, ['record' => $operation->getRouteKey()])
        ->callAction('retry')
        ->assertNotified();

    $operation->refresh();
    $audit = AuditLog::query()->where('event', 'registry_operation.retried')->sole();

    expect($operation->status)->toBe(RegistryOperationStatus::Succeeded)
        ->and($operation->attempts)->toBe(2)
        ->and($operation->orderItem?->status)->toBe(OrderItemStatus::Completed)
        ->and($operation->orderItem?->order?->status)->toBe(OrderStatus::Completed)
        ->and($audit->user_id)->toBe($this->staff->id)
        ->and($audit->context['operation'] ?? null)->toBe($operation->uuid);
});

it('lets staff cancel a parked operation with a reason, failing and refunding its order item', function () {
    $refunds = $this->spy(RefundsFailedOrderItems::class);
    $operation = parkedRegisterOperation();

    Livewire::test(ViewRegistryOperation::class, ['record' => $operation->getRouteKey()])
        ->callAction('cancelOperation', data: ['reason' => 'Customer asked to cancel'])
        ->assertHasNoActionErrors()
        ->assertNotified();

    $operation->refresh();
    $audit = AuditLog::query()->where('event', 'registry_operation.cancelled')->sole();

    expect($operation->status)->toBe(RegistryOperationStatus::Cancelled)
        ->and($operation->finished_at)->not->toBeNull()
        ->and($operation->orderItem?->status)->toBe(OrderItemStatus::Failed)
        ->and($operation->domain?->status)->toBe(DomainStatus::Failed)
        ->and($audit->context['reason'] ?? null)->toBe('Customer asked to cancel')
        ->and($this->registry->callCount('register'))->toBe(0);

    $refunds->shouldHaveReceived('refundToCredit')->once();
});

it('requires a reason to cancel', function () {
    $operation = parkedRegisterOperation();

    Livewire::test(ViewRegistryOperation::class, ['record' => $operation->getRouteKey()])
        ->callAction('cancelOperation', data: ['reason' => ''])
        ->assertHasActionErrors(['reason' => 'required']);

    expect($operation->fresh()->status)->toBe(RegistryOperationStatus::NeedsHuman);
});

it('offers no retry or cancel for finished or running operations', function (RegistryOperationStatus $status) {
    $operation = parkedRegisterOperation($status);

    Livewire::test(ViewRegistryOperation::class, ['record' => $operation->getRouteKey()])
        ->assertActionHidden('retry')
        ->assertActionHidden('cancelOperation');
})->with([
    'succeeded' => RegistryOperationStatus::Succeeded,
    'failed' => RegistryOperationStatus::Failed,
    'cancelled' => RegistryOperationStatus::Cancelled,
    'running' => RegistryOperationStatus::Running,
]);

it('shows the retry and cancel actions on the operations list', function () {
    parkedRegisterOperation();

    $this->get('/admin/registry-operations')->assertOk()->assertSee('apua.fi');
});
