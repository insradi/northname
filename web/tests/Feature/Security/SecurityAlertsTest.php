<?php

use App\Enums\AccountRole;
use App\Enums\DomainStatus;
use App\Enums\RegistryBackend as BackendName;
use App\Enums\RegistryOperationType;
use App\Models\AuditLog;
use App\Models\User;
use App\Notifications\SecurityAlert;
use App\Registry\BackendManager;
use App\Registry\Data\Nameserver;
use App\Registry\Pipeline\OperationQueue;
use App\Security\SecurityAlerts;
use Illuminate\Support\Facades\Notification;

beforeEach(function () {
    storefrontCatalogue();
    $this->registry = app(BackendManager::class)->fake();
    Notification::fake();
});

/**
 * @return list<string>
 */
function alertLines(User $user): array
{
    $alert = Notification::sent($user, SecurityAlert::class)->last();

    return $alert === null ? [] : $alert->toMail($user)->introLines;
}

it('alerts owners and technical members, not billing members, when a transfer code is shown', function () {
    [$owner, $account, $domain] = clientAreaDomain($this->registry);
    $technical = User::factory()->create();
    $billing = User::factory()->create();
    $account->users()->attach($technical->id, ['role' => AccountRole::Technical->value]);
    $account->users()->attach($billing->id, ['role' => AccountRole::Billing->value]);

    $this->actingAs($technical)->post(route('account.domains.transfer-code', $domain));
    $this->actingAs($technical)->post(route('account.domains.transfer-code.show', $domain), ['password' => 'password'])->assertOk();

    Notification::assertSentTo([$owner, $technical], SecurityAlert::class, fn (SecurityAlert $alert): bool => $alert->kind === SecurityAlerts::TRANSFER_CODE_SHOWN
        && $alert->domain === 'oma-nimi.com');
    Notification::assertNotSentTo($billing, SecurityAlert::class);

    $lines = implode("\n", alertLines($owner));

    expect($lines)->toContain($technical->name.' looked at the transfer code of oma-nimi.com')
        ->toContain('127.0.0.1')
        ->and(AuditLog::query()->where('event', 'security.alert_sent')->sole()->context)->toMatchArray(['kind' => 'transfer_code_shown', 'recipients' => 2]);
});

it('alerts when the nameservers change, through Northname or at the registry', function () {
    [$owner, , $domain] = clientAreaDomain($this->registry);
    $domain->nameservers()->create(['hostname' => 'ns1.vanha.fi', 'position' => 1]);
    $domain->nameservers()->create(['hostname' => 'ns2.vanha.fi', 'position' => 2]);

    $this->actingAs($owner)->put(route('account.domains.nameservers', $domain), ['nameservers' => "ns1.uusi.fi\nns2.uusi.fi"]);

    $alert = Notification::sent($owner, SecurityAlert::class)->sole();

    expect($alert->kind)->toBe(SecurityAlerts::NAMESERVERS_CHANGED)
        ->and($alert->details['before'])->toBe(['ns1.vanha.fi', 'ns2.vanha.fi'])
        ->and($alert->details['after'])->toBe(['ns1.uusi.fi', 'ns2.uusi.fi'])
        ->and($alert->details['source'])->toBe('northname')
        ->and(implode("\n", alertLines($owner)))->toContain('Before: ns1.vanha.fi, ns2.vanha.fi')->toContain('Now: ns1.uusi.fi, ns2.uusi.fi');

    // Someone changes them in the registrar's own panel; the next look at the registry notices.
    $this->registry->setNameservers('oma-nimi.com', [new Nameserver('ns1.muualla.com'), new Nameserver('ns2.muualla.com')]);
    app(OperationQueue::class)->queue(BackendName::Dynadot, RegistryOperationType::Sync, [], $domain);

    expect(Notification::sent($owner, SecurityAlert::class)->last()->details['source'])->toBe('registry')
        ->and(implode("\n", alertLines($owner)))->toContain('at the registry, outside Northname');

    // A look that finds nothing new says nothing.
    app(OperationQueue::class)->queue(BackendName::Dynadot, RegistryOperationType::Sync, [], $domain);

    Notification::assertSentToTimes($owner, SecurityAlert::class, 2);
});

it('says nothing when a sync fills in nameservers that were not known before', function () {
    [$owner, , $domain] = clientAreaDomain($this->registry);
    $this->registry->setNameservers('oma-nimi.com', [new Nameserver('ns1.northname.example'), new Nameserver('ns2.northname.example')]);

    app(OperationQueue::class)->queue(BackendName::Dynadot, RegistryOperationType::Sync, [], $domain);

    expect($domain->nameservers()->count())->toBe(2);
    Notification::assertNotSentTo($owner, SecurityAlert::class);
});

it('alerts when the holder details change at the registry', function () {
    [$owner, , $domain] = clientAreaDomain($this->registry);

    app(OperationQueue::class)->queue(BackendName::Dynadot, RegistryOperationType::SetContacts, [], $domain);

    Notification::assertSentTo($owner, SecurityAlert::class, fn (SecurityAlert $alert): bool => $alert->kind === SecurityAlerts::REGISTRANT_CHANGED);
    expect(implode("\n", alertLines($owner)))->toContain('The holder details of oma-nimi.com at the registry were changed');
});

it('alerts everyone looking after the accounts when two-factor authentication is turned off', function () {
    [$owner, $account] = clientAreaDomain($this->registry);
    $member = customerWithTwoFactor();
    $billing = User::factory()->create();
    $account->users()->attach($member->id, ['role' => AccountRole::Technical->value]);
    $account->users()->attach($billing->id, ['role' => AccountRole::Billing->value]);

    $this->actingAs($member)
        ->withSession(['auth.password_confirmed_at' => time()])
        ->delete('/user/two-factor-authentication')
        ->assertRedirect();

    expect($member->fresh()->two_factor_secret)->toBeNull();

    Notification::assertSentTo([$member, $owner], SecurityAlert::class, fn (SecurityAlert $alert): bool => $alert->kind === SecurityAlerts::TWO_FACTOR_DISABLED
        && $alert->details['by_staff'] === false);
    Notification::assertNotSentTo($billing, SecurityAlert::class);
    expect(implode("\n", alertLines($owner)))->toContain('Two-factor authentication was turned off for '.$member->name);
});

it('alerts when a domain moves to another registrar, however that was noticed', function () {
    [$owner, , $domain] = clientAreaDomain($this->registry);

    $domain->update(['status' => DomainStatus::TransferredOut]);

    Notification::assertSentTo($owner, SecurityAlert::class, fn (SecurityAlert $alert): bool => $alert->kind === SecurityAlerts::TRANSFERRED_AWAY);
    expect(implode("\n", alertLines($owner)))->toContain('oma-nimi.com is no longer with Northname');
});
