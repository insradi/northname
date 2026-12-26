<?php

use App\Enums\OwnRenewalCategory;
use App\Enums\OwnRenewalSource;
use App\Enums\RegistryBackend;
use App\Enums\StaffRole;
use App\Enums\TlsState;
use App\Filament\Dashboard\DashboardFigures;
use App\Filament\Resources\OwnRenewals\Pages\ManageOwnRenewals;
use App\Health\Tls\FakeTlsProbe;
use App\Health\Tls\TlsProbe;
use App\Health\Tls\TlsResult;
use App\Models\AuditLog;
use App\Models\Domain;
use App\Models\OwnRenewal;
use App\Models\Tld;
use App\Models\TldCost;
use App\Models\User;
use App\OwnRenewals\OwnRenewals;
use App\OwnRenewals\WhoisQuery;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Process;
use Livewire\Livewire;

/*
 * P55: "Our renewals", what Northname itself must renew or pay. Found automatically where it can be read (whois,
 * certificates, signatures, the Dynadot balance), entered by staff where it can't, and reminded at 60, 30 and 7 days.
 */

function whoisFiAnswer(): string
{
    return "domain.............: northname.example\nstatus.............: Registered\ncreated............: 15.9.2026 18:11:27\n"
        ."expires............: 15.9.2027 18:11:27\navailable..........: 15.10.2027 18:11:27\n";
}

/**
 * What the outside world answers: whois.fi, the web server's certificates and ns1/ns2's signatures.
 */
function ownRenewalsWorld(?string $whois, string $dig = "northname.example.\t3600\tIN\tRRSIG\tSOA 13 2 3600 20261008000000 20260917000000 55648 northname.example. c2lnbmF0dXJl\n"): void
{
    app()->instance(WhoisQuery::class, new class($whois) extends WhoisQuery
    {
        public function __construct(private readonly ?string $answer) {}

        public function query(string $server, string $question, int $timeoutSeconds = 10): ?string
        {
            return $this->answer;
        }
    });

    $expires = CarbonImmutable::parse('2026-12-26 11:20', 'UTC');
    app()->instance(TlsProbe::class, (new FakeTlsProbe)
        ->set('northname.example', new TlsResult(TlsState::Valid, $expires, ['northname.example'], "Let's Encrypt"))
        ->set('staging.northname.example', new TlsResult(TlsState::Valid, $expires, ['staging.northname.example'], "Let's Encrypt")));

    config([
        'northname.own_renewals.tls_hosts' => ['northname.example' => '192.0.2.1', 'staging.northname.example' => '192.0.2.1'],
        'northname.own_renewals.whois_servers' => ['example' => 'whois.fi'],
        'northname.own_renewals.epp_certificates' => base_path('tests/Fixtures/certificates'),
    ]);
    Process::fake(['*' => Process::result($dig)]);
}

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-09-29 08:00', 'UTC'));
});

it('finds the domain, the certificates, the signatures, the Dynadot balance and the next drill by itself', function () {
    ownRenewalsWorld(whoisFiAnswer());
    DashboardFigures::rememberDynadotBalance(12000, 5000, false);

    expect(app(OwnRenewals::class)->detect())->toBe(8);

    $due = OwnRenewal::query()->get()->mapWithKeys(fn (OwnRenewal $row): array => [(string) $row->getAttribute('detector_key') => $row->due_on?->toDateString()]);
    $dnssec = OwnRenewal::query()->where('detector_key', 'dnssec:northname.example')->sole();

    expect($due->all())->toBe([
        'domain:northname.example' => '2027-09-15',
        'tls:northname.example' => '2026-12-26',
        'tls:staging.northname.example' => '2026-12-26',
        'epp_certificate:production' => '2028-09-26',
        'epp_certificate:test' => '2028-09-26',
        'dnssec:northname.example' => '2026-10-08',
        'registry_balance:dynadot' => null,
        'drill:recovery' => '2026-10-29',
    ])
        ->and($dnssec->renews_itself)->toBeTrue()
        ->and($dnssec->getAttribute('detail'))->toContain('Key tag 55648')
        ->and(OwnRenewal::query()->where('detector_key', 'registry_balance:dynadot')->sole()->getAttribute('detail'))->toContain('enough for every Dynadot renewal')
        ->and(OwnRenewal::query()->whereNotNull('problem')->count())->toBe(0);
});

it('works out when the Dynadot balance stops covering the renewals', function () {
    ownRenewalsWorld(whoisFiAnswer());
    $tld = Tld::factory()->create(['backend' => RegistryBackend::Dynadot]);
    (new TldCost)->forceFill(['tld_id' => $tld->id, 'action' => 'renew', 'years' => 1, 'cost_cents' => 1000, 'currency' => 'EUR', 'source' => 'manual'])->save();
    Domain::factory()->for($tld)->create(['expires_at' => '2026-11-20 10:00:00']);
    Domain::factory()->for($tld)->create(['expires_at' => '2027-01-10 10:00:00']);
    DashboardFigures::rememberDynadotBalance(1500, 500, false);

    app(OwnRenewals::class)->detect();
    $balance = OwnRenewal::query()->where('detector_key', 'registry_balance:dynadot')->sole();

    // €15 pays the first renewal (€10) but not the second: top up three weeks before 2027-01-10.
    expect($balance->due_on?->toDateString())->toBe('2026-12-20')
        ->and($balance->getAttribute('detail'))->toContain('not enough');
});

it('keeps the date it last read when whois or a nameserver does not answer, and says so', function () {
    ownRenewalsWorld(whoisFiAnswer());
    app(OwnRenewals::class)->detect();

    ownRenewalsWorld(null, '');
    app(OwnRenewals::class)->detect();

    $domain = OwnRenewal::query()->where('detector_key', 'domain:northname.example')->sole();
    $dnssec = OwnRenewal::query()->where('detector_key', 'dnssec:northname.example')->sole();

    expect($domain->due_on?->toDateString())->toBe('2027-09-15')
        ->and($domain->problem)->toBe('whois.fi gave no expiry date this time.')
        ->and($dnssec->due_on?->toDateString())->toBe('2026-10-08')
        ->and($dnssec->problem)->toBe('ns1.northname.example and ns2.northname.example gave no signature this time.');
});

it('reminds owners and finance once per level, and things that renew themselves only when late', function () {
    $owner = User::factory()->staff()->create();
    $finance = User::factory()->staff(StaffRole::Finance)->create();
    $support = User::factory()->staff(StaffRole::Support)->create();

    OwnRenewal::create(['category' => OwnRenewalCategory::RegistrarFee, 'title' => 'Traficom registrar fee', 'due_on' => '2026-10-29', 'repeats' => 'yearly']);
    OwnRenewal::create([
        'source' => OwnRenewalSource::Detected, 'detector_key' => 'tls:example', 'category' => OwnRenewalCategory::TlsCertificate,
        'title' => 'TLS certificate for example', 'due_on' => '2026-10-24', 'renews_itself' => true,
    ]);
    $renewals = app(OwnRenewals::class);

    // The fee is 30 days away (so not the 60-day one too); the certificate, 25 days away, renews itself.
    expect($renewals->remind())->toBe(1)
        ->and($renewals->remind())->toBe(0)
        ->and(DB::table('notifications')->where('notifiable_id', $owner->id)->count())->toBe(1)
        ->and(DB::table('notifications')->where('notifiable_id', $finance->id)->count())->toBe(1)
        ->and(DB::table('notifications')->where('notifiable_id', $support->id)->count())->toBe(0);

    // Six days before, the certificate is late: certbot should have renewed it.
    $this->travelTo(CarbonImmutable::parse('2026-10-18 08:00', 'UTC'));
    expect($renewals->remind())->toBe(1);

    // A week before the fee.
    $this->travelTo(CarbonImmutable::parse('2026-10-22 08:00', 'UTC'));
    expect($renewals->remind())->toBe(1)
        ->and(DB::table('own_renewal_reminders')->count())->toBe(4);
});

it('lets finance add a renewal and mark it renewed, audited, but not support', function () {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $this->actingAs(User::factory()->staff(StaffRole::Finance)->withAppAuthentication()->create());

    Livewire::test(ManageOwnRenewals::class)
        ->callAction('create', ['title' => 'The servers', 'category' => 'hosting', 'due_on' => '2026-12-01', 'repeats' => 'monthly', 'amount_cents' => '38.50'])
        ->assertHasNoActionErrors();

    $renewal = OwnRenewal::query()->sole();

    expect($renewal->amount_cents)->toBe(3850)
        ->and($renewal->source)->toBe(OwnRenewalSource::Staff)
        ->and($renewal->nextDueOn()?->toDateString())->toBe('2027-01-01');

    Livewire::test(ManageOwnRenewals::class)
        ->callTableAction('markOwnRenewalRenewed', $renewal, ['next_due_on' => '2027-01-01'])
        ->assertHasNoTableActionErrors();

    expect($renewal->refresh()->due_on?->toDateString())->toBe('2027-01-01')
        ->and(AuditLog::query()->where('event', 'own_renewal.created')->where('actor_role', 'finance')->exists())->toBeTrue()
        ->and(AuditLog::query()->where('event', 'own_renewal.renewed')->exists())->toBeTrue();

    $this->actingAs(User::factory()->staff(StaffRole::Support)->withAppAuthentication()->create());

    Livewire::test(ManageOwnRenewals::class)
        ->assertActionHidden('create')
        ->assertTableActionHidden('markOwnRenewalRenewed', $renewal);
});

it('prints the calendar from the command line', function () {
    ownRenewalsWorld(whoisFiAnswer());

    DashboardFigures::rememberDynadotBalance(12000, 5000, false);

    $this->artisan('own-renewals:check', ['--no-reminders' => true])
        ->expectsOutputToContain('Domain northname.example')
        ->expectsOutputToContain('nothing due')
        ->expectsOutputToContain('8 found automatically')
        ->assertSuccessful();
});
