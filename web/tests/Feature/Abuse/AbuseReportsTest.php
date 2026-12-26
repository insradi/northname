<?php

use App\Abuse\AbuseReports;
use App\ClientArea\ClientAreaProblem;
use App\ClientArea\DomainActions;
use App\Enums\AbuseCategory;
use App\Enums\AbuseOutcome;
use App\Enums\AbuseReportStatus;
use App\Enums\StaffRole;
use App\Filament\Resources\AbuseReports\AbuseReportResource;
use App\Filament\Resources\AbuseReports\Pages\ViewAbuseReport;
use App\Filament\Resources\AbuseReports\Pages\ViewRestrictedAbuseReport;
use App\Filament\Resources\AbuseReports\RestrictedAbuseReportResource;
use App\Models\AbuseReport;
use App\Models\AuditLog;
use App\Models\User;
use App\Notifications\AbuseReportClosed;
use App\Notifications\AbuseReportedToHolder;
use App\Notifications\AbuseReportReceived;
use App\Notifications\DomainSuspensionChanged;
use App\Registry\BackendManager;
use Filament\Facades\Filament;
use Filament\Notifications\DatabaseNotification;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

/*
 * P48: abuse reports and domain suspension. A report comes in through the public form (or staff enter it), the
 * reporter gets a receipt, staff review it by its deadline, notify the holder, suspend the domain with a registry
 * hold and lift it again. Child sexual abuse material has a restricted queue of its own.
 */

beforeEach(function () {
    Notification::fake();
    $this->freezeTime();
    $this->registry = app(BackendManager::class)->fake();
});

/**
 * The form as a person sends it: after a while, with the hidden field left empty.
 *
 * @param  array<string, mixed>  $fields
 * @return array<string, mixed>
 */
function abuseForm(array $fields = []): array
{
    return [
        'category' => 'phishing',
        'domain' => 'https://login.oma-nimi.com/verify',
        'evidence' => "A fake bank login at https://login.oma-nimi.com/verify, seen today.\nIt asks for card numbers.",
        'email' => 'Reporter@Example.org',
        'started' => encrypt(now()->subMinute()->getTimestamp()),
        'website' => '',
        ...$fields,
    ];
}

function abuseStaff(StaffRole $role = StaffRole::Support): User
{
    $staff = User::factory()->staff($role)->withAppAuthentication()->create();
    test()->actingAs($staff);
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    return $staff;
}

it('takes a report from the public form, sends the receipt in the reporter’s language and tells the staff who handle abuse', function () {
    storefrontCatalogue();
    [, , $domain] = clientAreaDomain($this->registry);
    $support = User::factory()->staff(StaffRole::Support)->create();
    $finance = User::factory()->staff(StaffRole::Finance)->create();

    $this->get('/fi/abuse')->assertOk()->assertSee('Nettivihje')->assertSee('name="website"', false);
    $this->post('/fi/abuse', abuseForm())->assertRedirect('/fi/abuse');

    $report = AbuseReport::query()->sole();

    expect($report->domain_id)->toBe($domain->id)
        ->and($report->domain_name)->toBe('login.oma-nimi.com')
        ->and($report->category)->toBe(AbuseCategory::Phishing)
        ->and($report->status)->toBe(AbuseReportStatus::New)
        ->and($report->reporter_email)->toBe('reporter@example.org')
        ->and($report->locale)->toBe('fi')
        ->and($report->respond_by->toDateTimeString())->toBe(now()->addHours(24)->toDateTimeString())
        ->and($report->getAttribute('acknowledged_at'))->not->toBeNull();

    Notification::assertSentOnDemand(AbuseReportReceived::class, fn (AbuseReportReceived $notice, array $channels, AnonymousNotifiable $to): bool => $to->routes['mail'] === 'reporter@example.org' && $notice->locale === 'fi');
    Notification::assertSentTo($support, DatabaseNotification::class);
    Notification::assertNotSentTo($finance, DatabaseNotification::class);

    $this->get('/fi/abuse')->assertSee($report->reference());
});

it('thanks robots without storing anything, and takes five reports an hour from one address', function () {
    $this->post('/en/abuse', abuseForm(['website' => 'http://spam.example']))->assertRedirect('/en/abuse');
    $this->post('/en/abuse', abuseForm(['started' => encrypt(now()->getTimestamp())]))->assertRedirect('/en/abuse');
    $this->post('/en/abuse', abuseForm(['started' => 'forged']))->assertRedirect('/en/abuse');

    expect(AbuseReport::query()->count())->toBe(0);

    $this->post('/en/abuse', abuseForm())->assertRedirect('/en/abuse');
    $this->post('/en/abuse', abuseForm())->assertRedirect('/en/abuse');
    $this->post('/en/abuse', abuseForm())->assertTooManyRequests();

    expect(AbuseReport::query()->count())->toBe(2);
});

it('refuses a report without a domain or with a broken email address', function () {
    $this->post('/sv/abuse', abuseForm(['email' => 'not-an-address']))->assertSessionHasErrors('email');
    $this->post('/sv/abuse', abuseForm(['domain' => 'not a domain']))->assertSessionHasErrors('domain');
    $this->post('/sv/abuse', abuseForm(['category' => 'boring']))->assertSessionHasErrors('category');

    expect(AbuseReport::query()->count())->toBe(0);
});

it('takes a report through notice, hold, lift and close with the fake registry, audited, telling everyone concerned', function () {
    storefrontCatalogue();
    [$customer, , $domain] = clientAreaDomain($this->registry);
    $staff = abuseStaff();

    $report = app(AbuseReports::class)->receive([
        'category' => AbuseCategory::Malware,
        'domain' => 'oma-nimi.com',
        'evidence' => 'Serves malware at https://oma-nimi.com/x.exe',
        'email' => 'cert@example.org',
        'authority' => true,
    ], AbuseReport::SOURCE_STAFF, 'en', null, $staff);

    // From an authority: 24 hours to review.
    expect($report->respond_by->toDateTimeString())->toBe(now()->addHours(24)->toDateTimeString());

    Livewire::test(ViewAbuseReport::class, ['record' => $report->getRouteKey()])
        ->callAction('takeAbuseReport')
        ->callAction('notifyAbuseHolder')
        ->callAction('suspendDomain');

    // The notice reached the account's owner and, separately, the holder's own email.
    Notification::assertSentTo($customer, AbuseReportedToHolder::class);
    Notification::assertSentOnDemand(AbuseReportedToHolder::class);

    expect($this->registry->isHeld('oma-nimi.com'))->toBeTrue()
        ->and($domain->refresh()->isSuspended())->toBeTrue()
        ->and($domain->getAttribute('suspension_report_id'))->toBe($report->id);
    Notification::assertSentTo($customer, DomainSuspensionChanged::class, fn (DomainSuspensionChanged $notice): bool => $notice->suspended);

    // Meanwhile it can't be given a transfer code or changed, so it can't be moved out of reach.
    expect(fn () => app(DomainActions::class)->requestTransferCode($domain, $customer))->toThrow(ClientAreaProblem::class);
    $this->actingAs($customer)->get('/account/domains/oma-nimi.com')->assertOk()->assertSee('suspended', false);

    $this->actingAs($staff);
    Livewire::test(ViewAbuseReport::class, ['record' => $report->getRouteKey()])
        ->callAction('liftSuspension')
        ->callAction('closeAbuseReport', ['outcome' => AbuseOutcome::DomainSuspended->value, 'tell_reporter' => true]);

    expect($this->registry->isHeld('oma-nimi.com'))->toBeFalse()
        ->and($domain->refresh()->isSuspended())->toBeFalse()
        ->and($report->refresh()->status)->toBe(AbuseReportStatus::Closed)
        ->and($report->outcome)->toBe(AbuseOutcome::DomainSuspended);
    Notification::assertSentTo($customer, DomainSuspensionChanged::class, fn (DomainSuspensionChanged $notice): bool => ! $notice->suspended);
    Notification::assertSentOnDemand(AbuseReportClosed::class, fn (AbuseReportClosed $notice, array $channels, AnonymousNotifiable $to): bool => $to->routes['mail'] === 'cert@example.org');

    $audit = AuditLog::query()->where('context->abuse_report', $report->uuid);

    expect((clone $audit)->pluck('event')->all())->toContain(
        'abuse.report_received', 'abuse.report_taken', 'abuse.holder_notified', 'domain.suspension_requested',
        'domain.suspended', 'domain.suspension_lift_requested', 'domain.suspension_lifted', 'abuse.report_closed',
    )
        ->and((clone $audit)->where('event', 'abuse.report_taken')->value('actor_role'))->toBe('support');
});

it('keeps child sexual abuse material in the restricted queue, for owners only, and never warns the holder', function () {
    storefrontCatalogue();
    clientAreaDomain($this->registry);
    $owner = User::factory()->staff()->create();

    $report = app(AbuseReports::class)->receive([
        'category' => AbuseCategory::Csam,
        'domain' => 'oma-nimi.com',
        'evidence' => 'https://oma-nimi.com/gallery',
        'email' => 'someone@example.org',
    ], AbuseReport::SOURCE_WEB, 'en');

    // The receipt points to the police and the hotlines; only owners hear of it in the admin.
    Notification::assertSentOnDemand(AbuseReportReceived::class, fn (AbuseReportReceived $notice): bool => $notice->category === AbuseCategory::Csam);
    Notification::assertSentTo($owner, DatabaseNotification::class);

    $support = abuseStaff();
    expect(AbuseReportResource::getEloquentQuery()->count())->toBe(0)
        ->and(RestrictedAbuseReportResource::canViewAny())->toBeFalse();
    $this->get(RestrictedAbuseReportResource::getUrl('index'))->assertForbidden();
    Notification::assertNotSentTo($support, DatabaseNotification::class);

    abuseStaff(StaffRole::Owner);
    expect(RestrictedAbuseReportResource::getEloquentQuery()->count())->toBe(1);

    Livewire::test(ViewRestrictedAbuseReport::class, ['record' => $report->getRouteKey()])
        ->assertActionHidden('notifyAbuseHolder')
        ->callAction('recordHotlineReport', ['reference' => 'NV-2026-123'])
        ->callAction('suspendDomain');

    expect($report->refresh()->getAttribute('hotline_reference'))->toBe('NV-2026-123')
        ->and($this->registry->isHeld('oma-nimi.com'))->toBeTrue();
    Notification::assertNotSentTo(User::query()->where('is_staff', false)->get(), AbuseReportedToHolder::class);
});

it('reminds the staff who handle abuse of a report nobody has taken by its deadline, again every six hours', function () {
    $support = User::factory()->staff(StaffRole::Support)->create();
    $readOnly = User::factory()->staff(StaffRole::ReadOnly)->create();

    $report = app(AbuseReports::class)->receive([
        'category' => AbuseCategory::Spam,
        'domain' => 'elsewhere.example',
        'evidence' => 'Spam advertising elsewhere.example',
    ], AbuseReport::SOURCE_WEB, 'en');
    $reports = app(AbuseReports::class);

    // Spam has 72 hours; nothing is due before then.
    expect($reports->remindOverdue())->toBe(0);

    $this->travel(73)->hours();
    expect($reports->remindOverdue())->toBe(1)
        ->and($reports->remindOverdue())->toBe(0);

    $this->travel(6)->hours();
    expect($reports->remindOverdue())->toBe(1);

    // Once someone has taken it, the reminders stop.
    $reports->take($report->refresh(), $support);
    $this->travel(6)->hours();
    expect($reports->remindOverdue())->toBe(0);

    Notification::assertSentToTimes($support, DatabaseNotification::class, 3);
    Notification::assertNotSentTo($readOnly, DatabaseNotification::class);
    $this->artisan('abuse:remind')->assertSuccessful();
});
