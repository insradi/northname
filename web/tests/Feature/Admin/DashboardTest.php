<?php

use App\Enums\AxTaskStatus;
use App\Enums\BankEntryStatus;
use App\Enums\DriftField;
use App\Enums\DriftStatus;
use App\Enums\MailStatus;
use App\Enums\NodeJobKind;
use App\Enums\NodeJobStatus;
use App\Enums\OrderRiskStatus;
use App\Enums\OrderStatus;
use App\Enums\PaymentGateway;
use App\Enums\PaymentRequestStatus;
use App\Enums\RefundMethod;
use App\Enums\RefundStatus;
use App\Enums\RegistryBackend;
use App\Enums\RegistryCheckStatus;
use App\Enums\RegistryOperationStatus;
use App\Filament\Dashboard\DashboardFigures;
use App\Filament\Widgets\BillingAttention;
use App\Filament\Widgets\NeedsAttention;
use App\Filament\Widgets\SystemHealth;
use App\Filament\Widgets\TodayActivity;
use App\Models\Account;
use App\Models\AxTask;
use App\Models\BankStatement;
use App\Models\BankStatementEntry;
use App\Models\MailLog;
use App\Models\NodeJob;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentRequest;
use App\Models\Refund;
use App\Models\RegistryCheck;
use App\Models\RegistryDrift;
use App\Models\RegistryOperation;
use App\Models\UndeliverableEmail;
use App\Models\User;
use App\Support\Software;
use Carbon\CarbonInterface;
use Filament\Facades\Filament;
use Livewire\Livewire;

/*
 * P45: the admin dashboard counts what waits for a person, the money waiting, today's activity and what is broken,
 * exactly, and counts nothing that doesn't belong.
 */

beforeEach(function () {
    $this->actingAs(User::factory()->staff()->withAppAuthentication()->create());
    Filament::setCurrentPanel(Filament::getPanel('admin'));
});

it('says at the foot of the admin which version of the software runs, and to nobody else', function () {
    $version = trim((string) file_get_contents(base_path('VERSION')));

    expect($version)->toMatch('/^\d+\.\d+\.\d+$/')->and(Software::version())->toBe($version);

    $this->get('/admin')->assertOk()->assertSee("Northname {$version}");
    auth()->logout();
    $this->get('/en')->assertOk()->assertDontSee($version);
});

function dashboardAxTask(RegistryOperation $operation, AxTaskStatus $status, CarbonInterface $due): void
{
    (new AxTask)->forceFill(['registry_operation_id' => $operation->id, 'status' => $status->value, 'due_at' => $due])->save();
}

function dashboardDrift(string $name, DriftStatus $status): void
{
    RegistryDrift::create([
        'backend' => RegistryBackend::Dynadot,
        'domain_name' => $name,
        'field' => DriftField::Expiry,
        'ours' => '2027-01-01',
        'theirs' => '2028-01-01',
        'status' => $status,
        'detected_at' => now(),
        'last_seen_at' => now(),
    ]);
}

it('counts the queues that wait for a person, and nothing else', function () {
    RegistryOperation::factory()->count(2)->create(['status' => RegistryOperationStatus::NeedsHuman]);
    [$first, $second] = RegistryOperation::factory()->count(2)->create(['status' => RegistryOperationStatus::Waiting])->all();
    $done = RegistryOperation::factory()->create(['status' => RegistryOperationStatus::Succeeded]);

    dashboardAxTask($first, AxTaskStatus::Open, now()->subHour());
    dashboardAxTask($second, AxTaskStatus::InProgress, now()->addHours(5));
    // Done, however late it was: not overdue.
    dashboardAxTask($done, AxTaskStatus::Done, now()->subHours(2));

    foreach (['a.com', 'b.com', 'c.com'] as $name) {
        dashboardDrift($name, DriftStatus::Open);
    }

    dashboardDrift('d.com', DriftStatus::Dismissed);
    Order::factory()->create(['risk_status' => OrderRiskStatus::Review]);
    Order::factory()->create(['risk_status' => OrderRiskStatus::Cleared]);

    expect(app(DashboardFigures::class)->attention())->toBe([
        'needs_human' => 2,
        'waiting' => 2,
        'ax_overdue' => 1,
        'drift' => 3,
        'review' => 1,
    ]);

    Livewire::test(NeedsAttention::class)
        ->assertSeeInOrder(['Registry operations for a person', '2', 'Waiting on a registry', '2', '.ax tasks overdue', '1', 'Registry differences', '3', 'Orders held for review', '1']);
});

it('counts the money that waits for a customer or for staff', function () {
    $account = Account::factory()->create();

    foreach ([[PaymentRequestStatus::Open, 1500], [PaymentRequestStatus::Open, 2500], [PaymentRequestStatus::Paid, 9900]] as [$status, $cents]) {
        PaymentRequest::create(['account_id' => $account->id, 'gateway' => PaymentGateway::BankTransfer, 'status' => $status, 'amount_cents' => $cents]);
    }

    $statement = new BankStatement;
    $statement->forceFill(['file_name' => 'statement.xml', 'file_hash' => str_repeat('a', 64)])->save();

    foreach ([BankEntryStatus::Unmatched, BankEntryStatus::Matched] as $index => $status) {
        (new BankStatementEntry)->forceFill([
            'bank_statement_id' => $statement->id,
            'bank_reference' => 'ARCHIVE-'.$index,
            'amount_cents' => 1599,
            'status' => $status->value,
        ])->save();
    }

    foreach ([RefundStatus::Pending, RefundStatus::Completed] as $status) {
        Refund::create(['account_id' => $account->id, 'method' => RefundMethod::BankTransfer, 'status' => $status, 'amount_cents' => 500, 'currency' => 'EUR']);
    }

    Account::factory()->create(['frozen_at' => now(), 'frozen_reason' => 'Chargeback']);

    expect(app(DashboardFigures::class)->billing())->toBe([
        'open_requests' => 2,
        'open_cents' => 4000,
        'bank_lines' => 1,
        'refunds_pending' => 1,
        'frozen' => 1,
    ]);

    Livewire::test(BillingAttention::class)
        ->assertSeeInOrder(['Payment requests open', '2', '€40.00 waiting to be paid', 'Bank lines to place', '1', 'Refunds to send', '1', 'Frozen accounts', '1']);
});

it('counts today in UTC, and not yesterday', function () {
    $this->travelTo(now('UTC')->setTime(12, 0));

    Order::factory()->create(['placed_at' => now()]);
    Order::factory()->create(['placed_at' => now()->subDay()]);
    Order::factory()->create(['placed_at' => now()->subHour(), 'status' => OrderStatus::Paid, 'paid_at' => now(), 'total_cents' => 1199]);
    Payment::factory()->create(['amount_cents' => 1500, 'received_at' => now()]);
    Payment::factory()->create(['amount_cents' => 900, 'received_at' => now()->subDay()]);
    User::factory()->count(2)->create();
    User::factory()->create(['created_at' => now()->subDay()]);

    expect(app(DashboardFigures::class)->today())->toBe([
        'placed' => 2,
        'paid' => 1,
        'paid_cents' => 1199,
        'received_cents' => 1500,
        'customers' => 2,
    ]);

    Livewire::test(TodayActivity::class)
        ->assertSeeInOrder(['Orders placed', '2', 'Orders paid', '1', '€11.99 in total', 'Money received', '€15.00', 'New customers', '2']);
});

it('shows what is broken, and the readings the daily checks left behind', function () {
    (new NodeJob)->forceFill(['kind' => NodeJobKind::Epp->value, 'command' => 'domain.info', 'status' => NodeJobStatus::Failed->value])->save();
    $old = new NodeJob;
    $old->forceFill(['kind' => NodeJobKind::Epp->value, 'command' => 'domain.info', 'status' => NodeJobStatus::Failed->value, 'created_at' => now()->subDays(2), 'updated_at' => now()->subDays(2)]);
    $old->timestamps = false;
    $old->save();

    RegistryCheck::create(['backend' => RegistryBackend::Dynadot, 'source' => RegistryCheck::NIGHTLY, 'status' => RegistryCheckStatus::Failed, 'started_at' => now()]);
    RegistryCheck::create(['backend' => RegistryBackend::Dynadot, 'source' => RegistryCheck::NIGHTLY, 'status' => RegistryCheckStatus::Failed, 'started_at' => now()->subDays(3)]);
    MailLog::create(['recipient' => 'a@example.org', 'subject' => 'x', 'status' => MailStatus::Failed]);
    UndeliverableEmail::create(['address' => 'b@example.org', 'reason' => UndeliverableEmail::BOUNCE, 'first_seen_at' => now(), 'last_seen_at' => now()]);
    UndeliverableEmail::create(['address' => 'c@example.org', 'reason' => UndeliverableEmail::BOUNCE, 'first_seen_at' => now(), 'last_seen_at' => now(), 'cleared_at' => now()]);

    expect(app(DashboardFigures::class)->health())->toBe([
        'node_jobs_failed' => 1,
        'registry_checks_failed' => 1,
        'mail_failed' => 1,
        'undeliverable' => 1,
    ]);

    // Before the daily checks have run, the dashboard says so rather than guess.
    Livewire::test(SystemHealth::class)->assertSee('Not checked yet (daily)');

    DashboardFigures::rememberDynadotBalance(4200, 5000, true);
    DashboardFigures::rememberMargins(3, 1);

    Livewire::test(SystemHealth::class)
        ->assertSeeInOrder(['Dynadot balance', '€42.00', 'warning below €50.00', 'Pricing problems', '3', '1 would sell below cost'])
        ->assertSeeInOrder(['Registry checks failed', '1', 'Emails that failed', '1', 'Undeliverable addresses', '1']);

    // Only promo codes (P71).
    DashboardFigures::rememberMargins(2, 0, 2);
    Livewire::test(SystemHealth::class)->assertSeeInOrder(['Pricing problems', '2', '2 below cost with a promo code']);
});
