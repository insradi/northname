<?php

use App\Enums\DnssecState;
use App\Enums\HealthSeverity;
use App\Filament\Resources\DnsZones\DnsZoneResource;
use App\Filament\Resources\DnsZones\Pages\ListDnsZones;
use App\Filament\Resources\Domains\Pages\ListDomains;
use App\Filament\Resources\Orders\Pages\ListOrders;
use App\Filament\Resources\PaymentRequests\Pages\ListPaymentRequests;
use App\Models\Account;
use App\Models\DnsZone;
use App\Models\Domain;
use App\Models\DomainHealthCheck;
use App\Models\Order;
use App\Models\PaymentRequest;
use App\Models\User;
use App\Notifications\OrderPlaced;
use Filament\Facades\Filament;
use Livewire\Livewire;

/*
 * P45: two views earlier prompts left to the admin's design. Staff see which zones on Northname DNS the provider
 * doesn't have yet (P41), and each domain's latest health check (P64). Both are read-only.
 */

beforeEach(function () {
    $this->actingAs(User::factory()->staff()->withAppAuthentication()->create());
    Filament::setCurrentPanel(Filament::getPanel('admin'));
});

it('lists the zones on Northname DNS, which are behind and why, with no way to change them', function () {
    $account = Account::factory()->create(['name' => 'Vyöhyke Oy']);
    $current = DnsZone::create([
        'account_id' => $account->id, 'name' => 'ajan-tasalla.fi', 'version' => 3, 'published_version' => 3,
        'published_at' => now(), 'dnssec_state' => DnssecState::On,
    ]);
    $behind = DnsZone::create([
        'account_id' => $account->id, 'name' => 'jaljessa.com', 'version' => 5, 'published_version' => 3,
        'publish_error' => 'PowerDNS answered 500', 'dnssec_state' => DnssecState::Failed,
        'dnssec_problem' => DnsZone::PROBLEM_PUBLISH_FAILED,
    ]);

    Livewire::test(ListDnsZones::class)
        ->assertCanSeeTableRecords([$current, $behind])
        ->assertTableColumnStateSet('published', 'Up to date', $current)
        ->assertTableColumnStateSet('published', 'Behind by 2', $behind)
        ->assertSee('PowerDNS answered 500')
        ->assertSee('The registry did not take the DS record')
        ->filterTable('behind', true)
        ->assertCanSeeTableRecords([$behind])
        ->assertCanNotSeeTableRecords([$current]);

    expect(DnsZoneResource::getNavigationBadge())->toBe('1')
        ->and(DnsZoneResource::canCreate())->toBeFalse()
        ->and(DnsZoneResource::canEdit($behind))->toBeFalse()
        ->and(DnsZoneResource::canDelete($behind))->toBeFalse()
        ->and(DnsZoneResource::hasPage('edit'))->toBeFalse();
});

it('shows every domain\'s latest health check in the domains list, and filters on it', function () {
    $healthy = Domain::factory()->create(['name' => 'terve.com', 'unicode_name' => 'terve.com']);
    $broken = Domain::factory()->create(['name' => 'rikki.com', 'unicode_name' => 'rikki.com']);
    $unchecked = Domain::factory()->create(['name' => 'tarkistamaton.com', 'unicode_name' => 'tarkistamaton.com']);

    DomainHealthCheck::create(['domain_id' => $healthy->id, 'status' => HealthSeverity::Ok, 'findings' => [], 'checked_at' => now()]);
    DomainHealthCheck::create(['domain_id' => $broken->id, 'status' => HealthSeverity::Bad, 'findings' => [], 'checked_at' => now()]);

    Livewire::test(ListDomains::class)
        ->assertCanSeeTableRecords([$healthy, $broken, $unchecked])
        ->assertTableColumnFormattedStateSet('healthCheck.status', 'Healthy', $healthy)
        ->assertTableColumnFormattedStateSet('healthCheck.status', 'Problem', $broken)
        ->assertSee('Not checked yet')
        ->filterTable('health', HealthSeverity::Bad->value)
        ->assertCanSeeTableRecords([$broken])
        ->assertCanNotSeeTableRecords([$healthy, $unchecked]);
});

it('shows orders by the number customers are given, and finds one by it', function () {
    $order = Order::factory()->create();
    $other = Order::factory()->create();
    $number = OrderPlaced::number($order);

    Livewire::test(ListOrders::class)
        ->assertTableColumnFormattedStateSet('uuid', $number, $order)
        ->searchTable($number)
        ->assertCanSeeTableRecords([$order])
        ->assertCanNotSeeTableRecords([$other]);

    foreach ([$order, $other] as $placed) {
        PaymentRequest::create(['account_id' => $placed->account_id, 'order_id' => $placed->id, 'gateway' => 'bank_transfer', 'status' => 'open', 'amount_cents' => 1599]);
    }

    Livewire::test(ListPaymentRequests::class)
        ->searchTable($number)
        ->assertCanSeeTableRecords($order->paymentRequests)
        ->assertCanNotSeeTableRecords($other->paymentRequests);
});
