<?php

use App\Enums\BackupKind;
use App\Enums\BackupRunStatus;
use App\Enums\MailStatus;
use App\Enums\MonitorStatus;
use App\Enums\OwnRenewalCategory;
use App\Enums\OwnRenewalSource;
use App\Enums\RegistryBackend;
use App\Enums\StaffRole;
use App\Filament\Dashboard\DashboardFigures;
use App\Filament\Resources\MonitorChecks\Pages\ListMonitorChecks;
use App\Filament\Widgets\SystemHealth;
use App\Mail\DeliveryRules;
use App\Models\BackupRun;
use App\Models\MailLog;
use App\Models\MonitorCheck;
use App\Models\NameWatch;
use App\Models\NodeStatus;
use App\Models\OutsideWatcher;
use App\Models\OwnRenewal;
use App\Models\ScheduledRun;
use App\Models\Tld;
use App\Models\User;
use App\Monitoring\Check;
use App\Monitoring\CheckResult;
use App\Monitoring\Checks\BackupFreshness;
use App\Monitoring\Checks\Certificates;
use App\Monitoring\Checks\DiskSpace;
use App\Monitoring\Checks\EppConnection;
use App\Monitoring\Checks\FailedServices;
use App\Monitoring\Checks\MailDelivery;
use App\Monitoring\Checks\Margins;
use App\Monitoring\Checks\Nameservers;
use App\Monitoring\Checks\NodeHeartbeat;
use App\Monitoring\Checks\Packages;
use App\Monitoring\Checks\QueueWorkers;
use App\Monitoring\Checks\ScheduledWork;
use App\Monitoring\Checks\WatchedNames;
use App\Monitoring\Checks\Websites;
use App\Monitoring\Checks\WireGuardTunnel;
use App\Monitoring\DiskUsage;
use App\Monitoring\Monitor;
use App\Monitoring\MonitoringAlert;
use App\Monitoring\OutsideWatch;
use App\Monitoring\PackageAdvisories;
use App\Monitoring\QueueWorkerStatus;
use App\Monitoring\ScheduledRuns;
use App\Notifications\DomainReady;
use App\Settings\Groups\BackupSettings;
use App\Settings\Groups\EmailSettings;
use App\Settings\SettingsRepository;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Filament\Notifications\DatabaseNotification;
use Illuminate\Console\Events\ScheduledTaskFailed;
use Illuminate\Console\Events\ScheduledTaskFinished;
use Illuminate\Http\Client\Request;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Process;
use Livewire\Livewire;

/*
 * P04: monitoring. Every check answers ok, warning, failing or unknown. A failure that lasts its check's confirmation
 * time is emailed to Settings → Email → "Monitoring alerts to" and shown to owners, again every few hours while it
 * lasts, and its end too. Warnings and unknowns only show in the admin.
 */

const MONITORING_SOA = 'ns1.northname.example. hostmaster.northname.example. 2026100101 10800 3600 604800 3600';

/**
 * A healthy server. A test breaks one part through the returned world: what the websites answer (status by URL,
 * 0 = no connection), what dig gets at each address (output, '' = no answer, an int = exit code), free and total disk
 * in GB (null = the system won't say), and what Horizon says (null = Redis won't answer).
 */
function healthyServer(): ArrayObject
{
    $world = new ArrayObject([
        'web' => [],
        'dig' => [],
        'disk' => [50, 100],
        'queue' => ['running' => 1, 'paused' => 0, 'longest_wait' => 3, 'longest_queue' => 'default'],
    ]);

    Http::fake(function (Request $request) use ($world) {
        $status = $world['web'][$request->url()] ?? 200;

        return $status === 0
            ? Http::failedConnection('cURL error 7: Failed to connect (see https://curl.se/libcurl/c/libcurl-errors.html)')($request)
            : Http::response('', $status);
    });

    Process::fake(function (PendingProcess $process) use ($world) {
        $address = ltrim((string) collect((array) $process->command)->first(fn (string $part): bool => str_starts_with($part, '@')), '@');
        $answer = $world['dig'][$address] ?? MONITORING_SOA;

        if (is_int($answer)) {
            return Process::result('', 'not found', $answer);
        }

        return $answer === '' ? Process::result('', ';; connection timed out', 9) : Process::result($answer."\n");
    });

    app()->instance(DiskUsage::class, new class($world) extends DiskUsage
    {
        public function __construct(private readonly ArrayObject $world) {}

        public function of(string $path): ?array
        {
            $disk = $this->world['disk'];

            return $disk === null ? null : ['free' => $disk[0] * 1024 ** 3, 'total' => $disk[1] * 1024 ** 3];
        }
    });

    app()->instance(QueueWorkerStatus::class, new class($world) extends QueueWorkerStatus
    {
        public function __construct(private readonly ArrayObject $world) {}

        public function current(): ?array
        {
            return $this->world['queue'];
        }
    });

    serverFacts();

    NodeStatus::query()->create(['node' => NodeStatus::NODE, 'last_heartbeat_at' => now(), 'environment' => 'test', 'epp_connected' => true, 'worker_version' => '1.4.0']);

    foreach ([
        ['tls:northname.example', OwnRenewalCategory::TlsCertificate, 'TLS certificate for northname.example', 80],
        ['epp_certificate:test', OwnRenewalCategory::EppCertificate, 'Traficom EPP client certificate (test)', 700],
        ['dnssec:northname.example', OwnRenewalCategory::Dnssec, 'DNSSEC signatures of northname.example', 10],
    ] as [$key, $category, $title, $days]) {
        OwnRenewal::query()->create([
            'source' => OwnRenewalSource::Detected, 'detector_key' => $key, 'category' => $category, 'title' => $title,
            'due_on' => now()->addDays($days)->toDateString(), 'renews_itself' => true,
        ]);
    }

    $settings = app(SettingsRepository::class);
    $settings->set('email', 'mailer', 'smtp', null);
    $settings->set('email', EmailSettings::ALERT_TO, "ops@example.org\nkaisa@example.net", null);

    foreach ([
        'target' => 's3', 's3_endpoint' => 'https://s3.example.net', 's3_bucket' => 'nn', 's3_access_key' => 'KEY',
        's3_secret_key' => 'SECRET', 'restic_password' => 'PASSWORD', 'enabled' => true,
        BackupSettings::RECOVERY_KIT_CONFIRMED_AT => '2026-09-30T10:00:00+00:00',
    ] as $key => $value) {
        $settings->set('backups', $key, $value, null);
    }

    foreach ([[BackupKind::Backup, 5], [BackupKind::RestoreCheck, 4]] as [$kind, $hoursAgo]) {
        BackupRun::query()->create([
            'kind' => $kind, 'status' => BackupRunStatus::Succeeded, 'trigger' => BackupRun::SCHEDULE, 'snapshot' => str_repeat('c0ffee', 10).'beef',
            'bytes' => 48_000_000, 'started_at' => now()->subHours($hoursAgo), 'finished_at' => now()->subHours($hoursAgo),
        ]);
    }

    DashboardFigures::rememberMargins(0, 0);
    PackageAdvisories::remember([]);
    OutsideWatch::seen('home');

    return $world;
}

/**
 * What root writes for the app every minute (northname-facts).
 *
 * @param  list<string>  $failedUnits
 */
function serverFacts(?int $handshakeSecondsAgo = 30, array $failedUnits = [], int $writtenSecondsAgo = 20): void
{
    $path = sys_get_temp_dir().'/northname-facts-'.getmypid().'.json';
    config(['northname.monitoring.facts_file' => $path]);

    file_put_contents($path, (string) json_encode([
        'written_at' => now()->subSeconds($writtenSecondsAgo)->getTimestamp(),
        'wireguard_handshake' => $handshakeSecondsAgo === null ? null : now()->subSeconds($handshakeSecondsAgo)->getTimestamp(),
        'failed_units' => $failedUnits,
    ]));
}

/** While time passes in a test, node keeps sending its heartbeat, somebody outside keeps looking, and scheduled work gets done. */
function theRestGoesOn(): void
{
    NodeStatus::query()->update(['last_heartbeat_at' => now()]);
    OutsideWatcher::query()->update(['last_seen_at' => now()]);
    ScheduledRun::query()->update(['ended_well_at' => now()]);
}

/** A scheduled command ends, as Laravel says it: with an error it is "finished" first, and "failed" right after. */
function scheduledCommandEnds(string $command, int $code = 0): void
{
    $task = collect(ScheduledRuns::events())->sole(fn ($event): bool => ScheduledRuns::name($event) === $command);
    $task->exitCode = $code;
    event(new ScheduledTaskFinished($task, 0.5));

    if ($code !== 0) {
        event(new ScheduledTaskFailed($task, new Exception("Scheduled command [{$command}] failed with exit code [{$code}].")));
    }
}

/**
 * @param  class-string<Check>  $check
 */
function checkSays(string $check): CheckResult
{
    return app($check)->run();
}

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-10-01 12:00', 'UTC'));
    $this->owner = User::factory()->staff()->create();
});

afterEach(function () {
    @unlink(sys_get_temp_dir().'/northname-facts-'.getmypid().'.json');
});

it('finds a healthy server healthy, and tells nobody', function () {
    healthyServer();
    Notification::fake();

    $results = app(Monitor::class)->run();

    expect(collect($results)->map(fn (array $row): string => $row['check']->key().' '.$row['result']->status->value)->all())->toBe([
        'backups ok', 'disk ok', 'services ok', 'websites ok', 'errors ok', 'outside ok', 'nameservers ok', 'certificates ok', 'wireguard ok',
        'node ok', 'epp ok', 'queue ok', 'schedule ok', 'mail ok', 'margins ok', 'packages ok',
    ])
        ->and(MonitorCheck::query()->count())->toBe(16)
        ->and(MonitorCheck::query()->whereNotNull('failing_since')->count())->toBe(0);

    Notification::assertNothingSent();
});

it('emails a failure once it has lasted, reminds while it lasts, and says when it ends', function () {
    $world = healthyServer();
    Notification::fake();
    $monitor = app(Monitor::class);
    $world['web'] = ['https://northname.example/up' => 502];

    // Websites waits ten minutes before telling anyone: a restart isn't an outage.
    $monitor->run();
    $this->travel(5)->minutes();
    theRestGoesOn();
    $monitor->run();
    Notification::assertNothingSent();

    $this->travel(5)->minutes();
    theRestGoesOn();
    $monitor->run();

    Notification::assertSentOnDemandTimes(MonitoringAlert::class, 1);
    Notification::assertSentOnDemand(MonitoringAlert::class, fn (MonitoringAlert $alert, array $channels, AnonymousNotifiable $to): bool => $alert->kind === MonitoringAlert::FAILING
        && $alert->check === 'Websites over HTTPS'
        && str_contains($alert->message, 'northname.example at 192.0.34.96 answered HTTP 502')
        && $alert->since === '2026-10-01 12:00'
        && $to->routes['mail'] === ['ops@example.org', 'kaisa@example.net']);
    Notification::assertSentTo($this->owner, DatabaseNotification::class);

    $state = MonitorCheck::query()->where('key', 'websites')->sole();
    expect($state->status)->toBe(MonitorStatus::Failing)
        ->and($state->failing_since?->toDateTimeString())->toBe('2026-10-01 12:00:00');

    // Nothing more until the reminder is due.
    $this->travel(5)->hours();
    theRestGoesOn();
    $monitor->run();
    Notification::assertSentOnDemandTimes(MonitoringAlert::class, 1);

    $this->travel(1)->hours();
    theRestGoesOn();
    $monitor->run();
    Notification::assertSentOnDemand(MonitoringAlert::class, fn (MonitoringAlert $alert): bool => $alert->kind === MonitoringAlert::REMINDER);

    $world['web'] = [];
    $this->travel(5)->minutes();
    theRestGoesOn();
    $monitor->run();

    Notification::assertSentOnDemandTimes(MonitoringAlert::class, 3);
    Notification::assertSentOnDemand(MonitoringAlert::class, fn (MonitoringAlert $alert): bool => $alert->kind === MonitoringAlert::RESOLVED && $alert->since === '2026-10-01 12:00');
    expect(MonitorCheck::query()->where('key', 'websites')->sole()->failing_since)->toBeNull();
});

it('forgets a failure that ends before anyone was told, and never emails warnings', function () {
    $world = healthyServer();
    Notification::fake();
    $monitor = app(Monitor::class);

    $world['web'] = ['https://staging.northname.example/up' => 0];
    $monitor->run();
    $world['web'] = [];
    $this->travel(5)->minutes();
    theRestGoesOn();
    $monitor->run();

    $world['disk'] = [15, 100];
    $this->travel(5)->minutes();
    theRestGoesOn();
    $monitor->run();

    Notification::assertNothingSent();
    expect(MonitorCheck::query()->where('key', 'disk')->sole()->status)->toBe(MonitorStatus::Warning)
        ->and(MonitorCheck::query()->where('key', 'websites')->sole()->failing_since)->toBeNull();
});

it('keeps a failure open while the answer is unknown, without calling it fixed', function () {
    healthyServer();
    Notification::fake();
    $monitor = app(Monitor::class);

    serverFacts(handshakeSecondsAgo: 900);
    $monitor->run();
    $this->travel(5)->minutes();
    theRestGoesOn();
    serverFacts(handshakeSecondsAgo: 1200);
    $monitor->run();

    Notification::assertSentOnDemand(MonitoringAlert::class, fn (MonitoringAlert $alert): bool => $alert->kind === MonitoringAlert::FAILING && $alert->check === 'WireGuard tunnel to node');

    // The facts stop coming: not knowing isn't being fixed.
    $this->travel(5)->minutes();
    theRestGoesOn();
    serverFacts(handshakeSecondsAgo: 1500, writtenSecondsAgo: 3600);
    $monitor->run();

    $state = MonitorCheck::query()->where('key', 'wireguard')->sole();
    expect($state->status)->toBe(MonitorStatus::Unknown)
        ->and($state->failing_since?->toDateTimeString())->toBe('2026-10-01 12:00:00')
        ->and($state->message)->toContain('northname-facts.timer');
    Notification::assertSentOnDemandTimes(MonitoringAlert::class, 1);

    $this->travel(5)->minutes();
    theRestGoesOn();
    serverFacts();
    $monitor->run();

    Notification::assertSentOnDemand(MonitoringAlert::class, fn (MonitoringAlert $alert): bool => $alert->kind === MonitoringAlert::RESOLVED && $alert->check === 'WireGuard tunnel to node');
});

it('watches the backups: switched on, recent, reported back, restorable', function () {
    healthyServer();

    expect(checkSays(BackupFreshness::class)->message)->toContain('Last backup 2026-10-01 07:00 UTC, 45.8 MB')
        ->and(checkSays(BackupFreshness::class)->message)->toContain('Restore checked 2026-10-01 08:00 UTC');

    BackupRun::query()->create(['kind' => BackupKind::Backup, 'status' => BackupRunStatus::Failed, 'trigger' => BackupRun::SCHEDULE, 'finished_at' => now(), 'error' => 'Fatal: unable to open config file']);
    expect(checkSays(BackupFreshness::class))->toEqual(CheckResult::failing('The last backup, at 2026-10-01 12:00 UTC, failed: Fatal: unable to open config file'));

    BackupRun::query()->delete();
    BackupRun::query()->create(['kind' => BackupKind::Backup, 'status' => BackupRunStatus::Succeeded, 'trigger' => BackupRun::SCHEDULE, 'finished_at' => now()->subHours(27)]);
    expect(checkSays(BackupFreshness::class)->status)->toBe(MonitorStatus::Failing)
        ->and(checkSays(BackupFreshness::class)->message)->toContain('more than 26 hours ago');

    BackupRun::query()->delete();
    BackupRun::query()->create(['kind' => BackupKind::StorageTest, 'status' => BackupRunStatus::Requested, 'trigger' => BackupRun::STAFF]);
    $this->travel(25)->minutes();
    expect(checkSays(BackupFreshness::class)->message)->toBe('A storage test has waited for the server since 2026-10-01 12:00 UTC: is northname-backup.timer running?');

    // Just switched on: waiting for the first backup is no failure yet.
    BackupRun::query()->delete();
    expect(checkSays(BackupFreshness::class))->toEqual(CheckResult::warning('Waiting for the first backup (daily at 03:30 UTC, or Back up now).'));

    app(SettingsRepository::class)->set('backups', 'enabled', false, null);
    expect(checkSays(BackupFreshness::class)->status)->toBe(MonitorStatus::Warning);

    app()->instance('env', 'production');
    expect(checkSays(BackupFreshness::class)->status)->toBe(MonitorStatus::Failing);
});

it('knows the disk, the sites, the nameservers, the certificates and what root sees', function () {
    $world = healthyServer();

    $world['disk'] = [8, 100];
    expect(checkSays(DiskSpace::class)->status)->toBe(MonitorStatus::Failing);
    $world['disk'] = [4, 30];
    expect(checkSays(DiskSpace::class)->message)->toBe('Almost full: /: 4 GB free of 30 GB (13 %).');
    $world['disk'] = null;
    expect(checkSays(DiskSpace::class)->status)->toBe(MonitorStatus::Unknown);

    $world['web'] = ['https://northname.example/up' => 0];
    expect(checkSays(Websites::class)->message)->toBe('northname.example at 192.0.34.96: cURL error 7: Failed to connect; northname.example at 2620:0:2d0:96::1: cURL error 7: Failed to connect.');

    // IPv6 failing at both nameservers points at the gateway pin.
    $world['dig'] = ['2620:0:2d0:125::1' => '', '2620:0:2d0:126::1' => ''];
    expect(checkSays(Nameservers::class)->message)->toContain('Only IPv6 fails, everywhere');
    $world['dig'] = ['192.0.34.126' => str_replace('2026100101', '2026100102', MONITORING_SOA)];
    expect(checkSays(Nameservers::class))->toEqual(CheckResult::warning('The nameservers serve different versions of northname.example: ns1.northname.example (192.0.34.125) 2026100101, ns1.northname.example (2620:0:2d0:125::1) 2026100101, ns2.northname.example (192.0.34.126) 2026100102, ns2.northname.example (2620:0:2d0:126::1) 2026100101.'));
    $world['dig'] = ['192.0.34.125' => 127];
    expect(checkSays(Nameservers::class)->status)->toBe(MonitorStatus::Unknown);

    OwnRenewal::query()->where('detector_key', 'tls:northname.example')->update(['due_on' => now()->addDays(10)->toDateString()]);
    expect(checkSays(Certificates::class)->message)->toBe('TLS certificate for northname.example: 10 days left. Admin → Our renewals has what to do.');
    OwnRenewal::query()->delete();
    expect(checkSays(Certificates::class)->status)->toBe(MonitorStatus::Unknown);

    serverFacts(handshakeSecondsAgo: null, failedUnits: ['pdns.service', 'northname-horizon@staging.service']);
    expect(checkSays(WireGuardTunnel::class)->status)->toBe(MonitorStatus::Failing)
        ->and(checkSays(FailedServices::class)->message)->toStartWith('Failed: pdns.service, northname-horizon@staging.service');

    @unlink(config()->string('northname.monitoring.facts_file'));
    expect(checkSays(WireGuardTunnel::class)->status)->toBe(MonitorStatus::Unknown)
        ->and(checkSays(FailedServices::class)->status)->toBe(MonitorStatus::Unknown);
});

it('knows node, Traficom, the queue, email and prices', function () {
    $world = healthyServer();

    NodeStatus::query()->update(['epp_connected' => false, 'epp_error' => 'Login refused (2200): authentication error']);
    expect(checkSays(EppConnection::class)->message)->toBe('Not connected to Traficom (test registry): Login refused (2200): authentication error')
        ->and(app(EppConnection::class)->confirmMinutes())->toBe(60);

    NodeStatus::query()->update(['last_heartbeat_at' => now()->subMinutes(10)]);
    expect(checkSays(NodeHeartbeat::class)->status)->toBe(MonitorStatus::Failing)
        ->and(checkSays(EppConnection::class)->status)->toBe(MonitorStatus::Unknown);
    NodeStatus::query()->delete();
    expect(checkSays(NodeHeartbeat::class)->status)->toBe(MonitorStatus::Warning);

    $world['queue'] = ['running' => 0, 'paused' => 0, 'longest_wait' => 0, 'longest_queue' => null];
    expect(checkSays(QueueWorkers::class)->message)->toContain('Horizon isn’t running');
    $world['queue'] = ['running' => 1, 'paused' => 0, 'longest_wait' => 1800, 'longest_queue' => 'registry'];
    expect(checkSays(QueueWorkers::class)->message)->toContain('the registry queue to take 30 minutes');
    $world['queue'] = null;
    expect(checkSays(QueueWorkers::class)->status)->toBe(MonitorStatus::Unknown);

    foreach ([MailStatus::Sent, MailStatus::Failed, MailStatus::Held, MailStatus::Failed] as $status) {
        MailLog::query()->create(['recipient' => 'a@example.org', 'subject' => 'x', 'status' => $status, 'error' => 'Connection refused']);
    }
    expect(checkSays(MailDelivery::class)->status)->toBe(MonitorStatus::Warning);
    MailLog::query()->create(['recipient' => 'a@example.org', 'subject' => 'x', 'status' => MailStatus::Failed, 'error' => 'Connection refused']);
    expect(checkSays(MailDelivery::class)->message)->toBe('The last 3 emails weren’t accepted by the mail server: Connection refused');
    app(SettingsRepository::class)->set('email', 'mailer', 'log', null);
    expect(checkSays(MailDelivery::class)->status)->toBe(MonitorStatus::Warning);

    DashboardFigures::rememberMargins(40, 2);
    expect(checkSays(Margins::class)->status)->toBe(MonitorStatus::Failing)
        ->and(app(Margins::class)->remindHours())->toBe(24);
    // A promo code that sells below cost was somebody's decision (P71): no alarm, or it would hide one.
    DashboardFigures::rememberMargins(43, 0, 3);
    expect(checkSays(Margins::class)->status)->toBe(MonitorStatus::Warning)
        ->and(checkSays(Margins::class)->message)->toBe('40 pricing problem(s): endings without a markup rule or with a thin margin; 3 price(s) below cost with a promo code (Admin → Catalogue → Margins).');
    DashboardFigures::rememberMargins(3, 0, 3);
    expect(checkSays(Margins::class)->message)->toBe('3 price(s) below cost with a promo code (Admin → Catalogue → Margins).');
});

it('leaves the server as a whole to production once production runs the app', function () {
    healthyServer();
    app(Monitor::class)->run();

    config(['northname.server.production_artisan' => base_path('artisan')]);
    app(Monitor::class)->run();

    expect(MonitorCheck::query()->orderBy('key')->pluck('key')->all())->toBe(['epp', 'errors', 'mail', 'margins', 'node', 'packages', 'queue', 'schedule']);
});

it('delivers alerts where email is held, and sends a test alert from the admin and the command', function () {
    healthyServer();
    app()->instance('env', 'staging');
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $this->actingAs(User::factory()->staff()->withAppAuthentication()->create(['name' => 'Kaisa']));

    expect(app(DeliveryRules::class)->allows(['ops@example.org'], MonitoringAlert::class))->toBeTrue()
        ->and(app(DeliveryRules::class)->allows(['ops@example.org'], DomainReady::class))->toBeFalse();

    Livewire::test(ListMonitorChecks::class)
        ->assertSee('ops@example.org, kaisa@example.net')
        ->callAction('sendTestAlert')
        ->assertNotified('Sent to 2 address(es).');

    $log = MailLog::query()->sole();
    expect($log->status)->toBe(MailStatus::Sent)
        ->and($log->subject)->toBe('[Northname] Test alert')
        ->and($log->recipient)->toBe('ops@example.org, kaisa@example.net');

    $this->artisan('monitor:test-alert')->assertSuccessful();
    app(SettingsRepository::class)->set('email', EmailSettings::ALERT_TO, null, null);
    $this->artisan('monitor:test-alert')->assertFailed();

    $this->actingAs(User::factory()->staff(StaffRole::ReadOnly)->withAppAuthentication()->create());
    Livewire::test(ListMonitorChecks::class)->assertActionHidden('sendTestAlert');
});

it('writes the alert for a person in a hurry', function () {
    $mail = (new MonitoringAlert(MonitoringAlert::FAILING, 'Nameservers ns1 and ns2', 'No answer for northname.example SOA from ns2.northname.example (192.0.34.126).', '2026-10-01 11:50'))
        ->toMail(new AnonymousNotifiable);

    expect($mail->subject)->toBe('[Northname] Problem: Nameservers ns1 and ns2')
        ->and($mail->introLines)->toBe([
            'Nameservers ns1 and ns2 is failing:',
            'No answer for northname.example SOA from ns2.northname.example (192.0.34.126).',
            'Failing since 2026-10-01 11:50 UTC.',
            'Server server.northname.example, environment testing.',
        ])
        ->and($mail->actionUrl)->toEndWith('/admin/monitoring');
});

it('shows the checks in the admin and on the dashboard, and the command says what it found', function () {
    $world = healthyServer();
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $this->actingAs(User::factory()->staff(StaffRole::ReadOnly)->withAppAuthentication()->create());
    $world['disk'] = [3, 100];

    $this->artisan('monitor:check')->expectsOutputToContain('FAILING  Disk space on server')->assertFailed();
    // From the schedule the run did what it should: staff hear of the disk, and the log isn't filled with errors.
    $this->artisan('monitor:check --scheduled')->assertSuccessful();
    expect(collect(ScheduledRuns::events())->map(ScheduledRuns::name(...))->all())->toContain('monitor:check --scheduled', 'payments:reconcile --scheduled', 'retention:apply');

    $this->get('/admin/monitoring')->assertOk()->assertSeeInOrder(['Disk space on server', 'Almost full', 'Off-site backups']);

    Livewire::test(SystemHealth::class)
        ->assertSeeInOrder(['Off-site backup', '5 hours ago', 'Last good backup', 'Monitoring', '1 failing']);

    expect(app(DashboardFigures::class)->monitoring())->toMatchArray(['failing' => 1, 'warning' => 0, 'unknown' => 0]);
});

it('notices when what runs by itself no longer does', function () {
    $this->travelTo(CarbonImmutable::parse('2026-10-01 04:21', 'UTC'));
    $goesOn = function (string ...$except): void {
        ScheduledRun::query()->whereNotIn('command', $except)->update(['ended_well_at' => now(), 'updated_at' => now()]);
    };

    // The first time round nobody knows anything yet, and nobody is late.
    expect(checkSays(ScheduledWork::class)->message)->toBe('All '.count(ScheduledRuns::events()).' scheduled commands do their work.');
    scheduledCommandEnds('retention:apply');
    scheduledCommandEnds('domains:renewals');

    // One bad night shows in the admin; the second one is told, and why.
    $this->travelTo(CarbonImmutable::parse('2026-10-02 04:21', 'UTC'));
    $goesOn('retention:apply');
    scheduledCommandEnds('retention:apply', code: 1);
    expect(checkSays(ScheduledWork::class))->toEqual(CheckResult::warning('Went wrong the last time: retention:apply at 2026-10-02 04:21 UTC (it ended with code 1). It runs again at its next time; the app’s log has the reason (storage/logs).'));
    $this->travelTo(CarbonImmutable::parse('2026-10-03 04:21', 'UTC'));
    $goesOn('retention:apply');
    scheduledCommandEnds('retention:apply', code: 1);
    expect(checkSays(ScheduledWork::class))->toEqual(CheckResult::failing('Not done as it should: retention:apply not since 2026-10-01 04:21 UTC (it ended with code 1). The app’s log has the reason (storage/logs).'));
    $goesOn('retention:apply');
    scheduledCommandEnds('retention:apply');
    expect(checkSays(ScheduledWork::class)->status)->toBe(MonitorStatus::Ok);

    // An hourly one that hangs, or whose lock was left behind, ends neither well nor badly.
    $this->travelTo(CarbonImmutable::parse('2026-10-03 06:59', 'UTC'));
    $goesOn('domains:renewals');
    ScheduledRun::query()->where('command', 'domains:renewals')->update(['ended_well_at' => '2026-10-03 05:00:20']);
    expect(checkSays(ScheduledWork::class)->status)->toBe(MonitorStatus::Ok);
    $this->travelTo(CarbonImmutable::parse('2026-10-03 07:05', 'UTC'));
    $goesOn('domains:renewals');
    expect(checkSays(ScheduledWork::class)->message)->toStartWith('Not done as it should: domains:renewals not since 2026-10-03 05:00 UTC. ');

    // The scheduler was off for two days, while the shop moved to another server: what fell into that time isn't late.
    ScheduledRun::query()->create(['command' => 'gone:away', 'expected_from' => now(), 'updated_at' => now()]);
    $this->travelTo(CarbonImmutable::parse('2026-10-05 12:00', 'UTC'));
    scheduledCommandEnds('notices:send');
    expect(checkSays(ScheduledWork::class)->status)->toBe(MonitorStatus::Ok)
        ->and(ScheduledRun::query()->where('command', 'gone:away')->exists())->toBeFalse();
});

it('writes down only what is news about work done every minute, and never stops the scheduler', function () {
    scheduledCommandEnds('notices:send');
    $this->travel(2)->minutes();
    scheduledCommandEnds('notices:send');
    expect(ScheduledRun::query()->sole()->ended_well_at?->toDateTimeString())->toBe('2026-10-01 12:00:00');
    $this->travel(3)->minutes();
    scheduledCommandEnds('notices:send');
    expect(ScheduledRun::query()->sole()->ended_well_at?->toDateTimeString())->toBe('2026-10-01 12:05:00');
    scheduledCommandEnds('notices:send', code: 255);
    $this->travel(1)->minutes();
    scheduledCommandEnds('notices:send');
    expect(ScheduledRun::query()->sole())->problem->toBeNull()->ended_well_at->toDateTimeString()->toBe('2026-10-01 12:06:00');

    // Nothing can be written down: the work goes on all the same.
    Exceptions::fake();
    ScheduledRun::saving(fn () => throw new RuntimeException('The database is away.'));
    scheduledCommandEnds('notices:send', code: 1);
    Exceptions::assertReported(RuntimeException::class);
});

it('hears of security problems in the packages, from Composer, once a night', function () {
    $says = fn () => checkSays(Packages::class);
    $answer = ['advisories' => [], 'abandoned' => []];
    $code = 0;
    Process::fake(function (PendingProcess $process) use (&$answer, &$code) {
        expect($process->command)->toBe(['composer', 'audit', '--locked', '--no-dev', '--abandoned=ignore', '--format=json', '--no-interaction']);

        return Process::result(is_array($answer) ? (string) json_encode($answer) : '', 'curl error 6 while downloading https://packagist.org: Could not resolve host', $code);
    });

    expect($says()->status)->toBe(MonitorStatus::Unknown);
    $this->artisan('packages:check')->expectsOutputToContain('0 known security problem(s)')->assertSuccessful();
    expect($says())->toEqual(CheckResult::ok('Nothing known, as of 2026-10-01 12:00 UTC.'));

    $code = 1;
    $answer['advisories'] = ['guzzlehttp/guzzle' => [['advisoryId' => 'PKSA-1', 'cve' => 'CVE-2026-1', 'title' => 'Cookies leak'], ['advisoryId' => 'PKSA-2', 'cve' => null, 'title' => 'Another']]];
    $this->artisan('packages:check')->expectsOutputToContain('guzzlehttp/guzzle: CVE-2026-1 Cookies leak')->assertSuccessful();
    expect($says()->status)->toBe(MonitorStatus::Failing)
        ->and($says()->message)->toStartWith('A security problem has been published in: guzzlehttp/guzzle (CVE-2026-1, Cookies leak); guzzlehttp/guzzle (PKSA-2, Another). Update')
        ->and(app(Packages::class)->remindHours())->toBe(24);

    // No answer changes nothing of what is known.
    $answer = null;
    $code = 100;
    $this->artisan('packages:check')->expectsOutputToContain('Packagist gave no answer: curl error 6')->assertFailed();
    expect($says()->status)->toBe(MonitorStatus::Failing);
    PackageAdvisories::remember([]);
    $this->travel(4)->days();
    expect($says())->toEqual(CheckResult::unknown('Packagist hasn’t been asked since 2026-10-01.'));
    $code = 127;
    $this->artisan('packages:check')->expectsOutputToContain('Composer isn’t installed')->assertFailed();
});

it('has nothing to ask a registry nobody has set up, and that is no error', function (string $command) {
    storefrontCatalogue();
    Tld::query()->create(['name' => 'ovh', 'backend' => RegistryBackend::Ovh, 'is_active' => true, 'allowed_years' => [1]]);
    Http::preventStrayRequests();

    $this->artisan($command)->expectsOutputToContain('is not set up yet')->assertSuccessful();
})->with(['dynadot:sync-prices', 'dynadot:check-balance', 'ovh:sync-prices', 'ovh:check-balance']);

it('knows whether the names customers have us watch are looked up', function () {
    expect(app(WatchedNames::class)->applies())->toBeFalse();

    NameWatch::factory()->create(['domain' => 'tuore.example', 'looked_at' => now()->subHours(20)]);
    expect(app(WatchedNames::class)->applies())->toBeTrue()
        ->and(checkSays(WatchedNames::class))->toEqual(CheckResult::ok('Every watched name (1) was looked up within the last two days.'));

    NameWatch::factory()->create(['domain' => 'vanha.example', 'looked_at' => now()->subHours(50), 'problem' => 'rdap.example turned the question down (403).']);
    NameWatch::factory()->create(['domain' => 'ohi.example', 'looked_at' => now()->subHours(90), 'ended_at' => now()]);

    expect(checkSays(WatchedNames::class)->status)->toBe(MonitorStatus::Warning)
        ->and(checkSays(WatchedNames::class)->message)->toStartWith('1 of 2 watched names')
        ->and(checkSays(WatchedNames::class)->message)->toContain('rdap.example turned the question down (403). See Registry');
});
