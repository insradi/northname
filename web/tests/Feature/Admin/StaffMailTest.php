<?php

use App\Enums\StaffRole;
use App\Filament\Resources\Staff\Pages\ListStaff;
use App\Models\AuditLog;
use App\Models\MailLog;
use App\Models\User;
use App\Monitoring\CheckResult;
use App\Monitoring\Checks\DiskSpace;
use App\Monitoring\MonitoringAlert;
use App\Monitoring\MonitoringAlerts;
use App\Settings\Groups\EmailSettings;
use App\Settings\SettingsRepository;
use App\StaffMail\AdminNews;
use App\StaffMail\StaffMail;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Filament\Notifications\Notification as AdminNotification;
use Illuminate\Notifications\ChannelManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

/*
 * P56: what waits in the admin also reaches staff by email: the headlines, all in one email, to each one's own address.
 */

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-24 10:00', 'UTC'));
    $this->owner = User::factory()->staff()->withAppAuthentication()->create(['email' => 'omistaja@example.org']);
});

/** Something for staff to look at, as every part of the app says it. */
function adminNews(string $title, string $status = 'warning', ?User $to = null): void
{
    AdminNotification::make()->status($status)->title($title)->body('Anna Virtanen, anna@example.net')->sendToDatabase($to ?? test()->owner);
}

function staffMail(): int
{
    return app(StaffMail::class)->run();
}

it('sends each of them what they haven’t seen, once, and nothing about a customer', function () {
    $other = User::factory()->staff(StaffRole::Support)->create();
    adminNews('New support request SR-000001');
    adminNews('New support request SR-000001', to: $other);

    // Whoever is at the admin sees it there.
    expect(staffMail())->toBe(0);
    $this->travel(6)->minutes();
    DB::table('notifications')->where('notifiable_id', $other->id)->update(['read_at' => now()]);
    Notification::fake();
    $this->artisan('staff:mail')->expectsOutputToContain('1 staff member(s) told')->assertSuccessful();
    expect(staffMail())->toBe(0);

    Notification::assertSentToTimes($this->owner, AdminNews::class, 1);
    Notification::assertNotSentTo($other, AdminNews::class);
    Notification::assertSentTo($this->owner, function (AdminNews $news, array $channels, User $to, ?string $locale): bool {
        $mail = $news->toMail($to);

        expect($mail->subject)->toBe('[Northname] New support request SR-000001')
            ->and($mail->introLines)->toBe(['This waits in the admin:', '10:00 UTC: New support request SR-000001'])
            ->and($mail->actionUrl)->toEndWith('/admin')
            ->and($mail->render()->toHtml())->not->toContain('Anna')
            ->and($locale)->toBe('en');

        return true;
    });
});

it('puts everything into one email, and waits half an hour with the next unless it is urgent', function () {
    $real = app(ChannelManager::class);
    adminNews('An order is waiting to be checked');
    $this->travel(1)->minutes();
    adminNews('A transfer has been waiting too long');
    $this->travel(6)->minutes();
    Notification::fake();
    $sent = fn (): array => Notification::sent($this->owner, AdminNews::class)->map(fn (AdminNews $news): array => array_column($news->news, 'title'))->all();
    expect(staffMail())->toBe(1)
        ->and($sent())->toBe([['An order is waiting to be checked', 'A transfer has been waiting too long']])
        ->and(Notification::sent($this->owner, AdminNews::class)->sole()->toMail($this->owner)->subject)->toBe('[Northname] 2 things in the admin');

    Notification::swap($real);
    adminNews('Pricing needs attention');
    $this->travel(6)->minutes();
    Notification::fake();
    expect(staffMail())->toBe(0);

    // It takes the other along.
    Notification::swap($real);
    adminNews('Dynadot balance is running out', 'danger');
    $this->travel(6)->minutes();
    Notification::fake();
    expect(staffMail())->toBe(1)->and($sent())->toBe([['Pricing needs attention', 'Dynadot balance is running out']]);

    Notification::swap($real);
    adminNews('An invitation needs a look');
    $this->travel(31)->minutes();
    Notification::fake();
    expect(staffMail())->toBe(1)->and($sent())->toBe([['An invitation needs a look']]);
});

it('doesn’t repeat what monitoring has emailed itself', function () {
    $settings = app(SettingsRepository::class);
    $settings->set('email', 'mailer', 'smtp', null);
    $settings->set('email', EmailSettings::ALERT_TO, 'Omistaja@example.org', null);
    $second = User::factory()->staff()->create(['email' => 'toinen@example.org']);
    app(MonitoringAlerts::class)->failing(app(DiskSpace::class), CheckResult::failing('Almost full'), now());
    $this->travel(6)->minutes();

    // The other owner isn't on that list, so it is news to them.
    expect(staffMail())->toBe(1)
        ->and(MailLog::query()->orderBy('id')->get()->map(fn (MailLog $log): array => [$log->recipient, $log->notification])->all())->toBe([
            ['omistaja@example.org', MonitoringAlert::class],
            [$second->email, AdminNews::class],
        ])
        ->and(staffMail())->toBe(0);
});

it('writes to nobody who doesn’t want it, and doesn’t dig up old news', function () {
    adminNews('An order is waiting to be checked');
    $this->travel(6)->minutes();
    Notification::fake();
    app(SettingsRepository::class)->set('email', 'tell_staff', false, null);
    expect(staffMail())->toBe(0);

    app(SettingsRepository::class)->set('email', 'tell_staff', true, null);
    $this->owner->forceFill(['wants_admin_emails' => false])->save();
    expect(staffMail())->toBe(0);

    $this->owner->forceFill(['wants_admin_emails' => true])->save();
    $this->travel(1)->days();
    expect(staffMail())->toBe(0);
    Notification::assertNothingSent();
});

it('lets staff stop their own emails, and owners anybody’s', function () {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $reader = User::factory()->staff(StaffRole::ReadOnly)->withAppAuthentication()->create();

    $this->actingAs($reader);
    Livewire::test(ListStaff::class)
        ->assertTableActionHidden('staffEmails', $this->owner)
        ->callTableAction('staffEmails', $reader)
        ->assertNotified('No more emails.');
    expect($reader->refresh()->wants_admin_emails)->toBeFalse();

    $this->actingAs($this->owner);
    Livewire::test(ListStaff::class)->callTableAction('staffEmails', $reader)->assertNotified('They get emails.');
    expect($reader->refresh()->wants_admin_emails)->toBeTrue()
        ->and(AuditLog::query()->where('event', 'staff.emails_changed')->pluck('user_id')->all())->toBe([$reader->id, $this->owner->id]);
});
