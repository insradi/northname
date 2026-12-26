<?php

use App\Enums\AccountRole;
use App\Enums\DomainStatus;
use App\Enums\RegistryOperationStatus;
use App\Enums\RegistryOperationType;
use App\Enums\TransferAwayStatus;
use App\Models\AuditLog;
use App\Models\RegistryOperation;
use App\Models\TransferAwayRequest;
use App\Models\User;
use App\Notifications\SecurityAlert;
use App\Registry\BackendManager;
use App\Registry\Data\TransferAwayState;
use App\Security\SecurityAlerts;
use App\Security\SecurityLinks;
use Illuminate\Support\Facades\Notification;

beforeEach(function () {
    storefrontCatalogue();
    $this->registry = app(BackendManager::class)->fake();
    Notification::fake();
});

it('asks only about unlocked domains at registries that report transfers away', function () {
    clientAreaDomain($this->registry, 'lukittu.com');
    [, , $unlocked] = clientAreaDomain($this->registry, 'auki.com');
    [, , $fi] = clientAreaDomain($this->registry, 'avoin.fi');
    $unlocked->update(['transfer_lock' => false]);
    $fi->update(['transfer_lock' => false]);

    $this->artisan('registry:poll-transfers-away')->assertSuccessful();

    expect(RegistryOperation::query()->where('type', RegistryOperationType::TransferAwayStatus->value)->pluck('domain_id')->all())->toBe([$unlocked->id])
        ->and(TransferAwayRequest::query()->count())->toBe(0);
});

it('alerts once about a request to move a domain away, with a deny link that works without signing in', function () {
    [$owner, $account, $domain] = clientAreaDomain($this->registry);
    $technical = User::factory()->create();
    $account->users()->attach($technical->id, ['role' => AccountRole::Technical->value]);
    $domain->update(['transfer_lock' => false]);
    $this->registry->requestTransferAway('oma-nimi.com', 'AWAY-1');

    $this->artisan('registry:poll-transfers-away')->assertSuccessful();

    $request = TransferAwayRequest::query()->sole();

    expect($request->status)->toBe(TransferAwayStatus::Pending)
        ->and($request->reference)->toBe('AWAY-1')
        ->and(AuditLog::query()->where('event', 'domain.transfer_away_requested')->exists())->toBeTrue();

    Notification::assertSentTo([$owner, $technical], SecurityAlert::class, fn (SecurityAlert $alert): bool => $alert->kind === SecurityAlerts::TRANSFER_AWAY_REQUESTED);

    // An hour later the same request is not alerted again.
    $this->travel(61)->minutes();
    $this->artisan('registry:poll-transfers-away')->assertSuccessful();

    Notification::assertSentToTimes($owner, SecurityAlert::class, 1);

    // The link in the email: opening it changes nothing, the button on the page denies the transfer.
    $link = (string) Notification::sent($technical, SecurityAlert::class)->sole()->toMail($technical)->actionUrl;

    expect($link)->toContain('/security/transfers-away/'.$request->uuid.'/'.$technical->id);

    $this->get($link)->assertOk()->assertSee('Deny the transfer');

    expect($request->fresh()->status)->toBe(TransferAwayStatus::Pending);

    $this->post($link)->assertOk()->assertSee('The transfer was denied, and the domain is locked again.');

    expect($request->fresh()->status)->toBe(TransferAwayStatus::Denied)
        ->and($this->registry->transferAwayState('oma-nimi.com', 'AWAY-1'))->toBe(TransferAwayState::Closed)
        ->and(RegistryOperation::query()->where('type', RegistryOperationType::DenyTransferAway->value)->sole()->status)->toBe(RegistryOperationStatus::Succeeded)
        ->and($domain->fresh()->transfer_lock)->toBeTrue()
        ->and(AuditLog::query()->where('event', 'domain.transfer_away_deny_requested')->where('user_id', $technical->id)->exists())->toBeTrue();

    Notification::assertSentTo($owner, SecurityAlert::class, fn (SecurityAlert $alert): bool => $alert->kind === SecurityAlerts::TRANSFER_AWAY_DENIED
        && $alert->details['by'] === $technical->name);
});

it('refuses a deny link that has expired, was changed, or belongs to someone no longer in the account', function () {
    [, $account, $domain] = clientAreaDomain($this->registry);
    $technical = User::factory()->create();
    $account->users()->attach($technical->id, ['role' => AccountRole::Technical->value]);
    $domain->update(['transfer_lock' => false]);
    $this->registry->requestTransferAway('oma-nimi.com');
    $this->artisan('registry:poll-transfers-away');
    $request = TransferAwayRequest::query()->sole();
    $link = SecurityLinks::transferAway($request, $technical);

    $this->get($link.'0')->assertForbidden()->assertSee('This link has expired');

    $account->users()->detach($technical->id);

    $this->post($link)->assertStatus(422)->assertSee('Only the account’s owners and technical members can do this.', false);

    $this->travel(6)->days();

    $this->get($link)->assertForbidden()->assertSee('This link has expired');

    expect($request->fresh()->status)->toBe(TransferAwayStatus::Pending)
        ->and($this->registry->callCount('denyTransferAway'))->toBe(0);
});

it('denies from the domain page too, for owners and technical members only', function () {
    [$owner, $account, $domain] = clientAreaDomain($this->registry);
    $billing = User::factory()->create();
    $account->users()->attach($billing->id, ['role' => AccountRole::Billing->value]);
    $domain->update(['transfer_lock' => false]);
    $this->registry->requestTransferAway('oma-nimi.com');
    $this->artisan('registry:poll-transfers-away');
    $request = TransferAwayRequest::query()->sole();

    $this->actingAs($owner)->get(route('account.domains.show', $domain))
        ->assertOk()
        ->assertSee('Someone asked to move oma-nimi.com to another registrar')
        ->assertSee('Deny the transfer');

    $this->actingAs($billing)->post(route('account.domains.transfers-away.deny', [$domain, $request]))
        ->assertSessionHasErrorsIn('transferAway', ['deny']);

    $this->actingAs($owner)->post(route('account.domains.transfers-away.deny', [$domain, $request]))
        ->assertRedirect(route('account.domains.show', $domain));

    expect($request->fresh()->status)->toBe(TransferAwayStatus::Denied);

    // A second deny finds nothing left to deny.
    $this->actingAs($owner)->post(route('account.domains.transfers-away.deny', [$domain, $request]))
        ->assertSessionHasErrorsIn('transferAway', ['deny']);
});

it('marks a domain that moved away and tells its owners', function () {
    [$owner, , $domain] = clientAreaDomain($this->registry);
    $domain->update(['transfer_lock' => false]);
    $this->registry->requestTransferAway('oma-nimi.com');
    $this->artisan('registry:poll-transfers-away');
    $request = TransferAwayRequest::query()->sole();

    $this->registry->completeTransferAway('oma-nimi.com');
    $this->travel(61)->minutes();
    $this->artisan('registry:poll-transfers-away');

    expect($request->fresh()->status)->toBe(TransferAwayStatus::Completed)
        ->and($domain->fresh()->status)->toBe(DomainStatus::TransferredOut);

    Notification::assertSentTo($owner, SecurityAlert::class, fn (SecurityAlert $alert): bool => $alert->kind === SecurityAlerts::TRANSFERRED_AWAY);
});
