<?php

use App\ClientArea\ClientAreaProblem;
use App\Dns\DnsHistory;
use App\Dns\DnsHosting;
use App\Dns\Records\RecordInput;
use App\Dns\Templates\TemplateApplier;
use App\Dns\Templates\TemplateLibrary;
use App\Enums\AccountRole;
use App\Enums\DnsChangeKind;
use App\Enums\DnsRecordType;
use App\Models\AuditLog;
use App\Models\DnsRecord;
use App\Models\DnsZone;
use App\Models\DnsZoneChange;
use App\Registry\BackendManager;
use Illuminate\Support\Facades\Notification;

beforeEach(function () {
    storefrontCatalogue();
    $this->registry = app(BackendManager::class)->fake();
    $this->dns = fakeDns();
    Notification::fake();
    [$this->user, , $this->domain, $this->zone] = northnameDnsDomain($this->registry);
});

/**
 * The zone's records as "name TYPE ttl content" lines, sorted.
 *
 * @return list<string>
 */
function historyZoneLines(DnsZone $zone): array
{
    $lines = $zone->records()->get()->map(fn (DnsRecord $record): string => "{$record->name} {$record->type->value} {$record->ttl} {$record->content}")->all();
    sort($lines);

    return array_values($lines);
}

function latestChange(): DnsZoneChange
{
    return DnsZoneChange::query()->latest('id')->firstOrFail();
}

it('keeps every change with who made it and what it removed and added', function () {
    $hosting = app(DnsHosting::class);
    $zoneName = $this->zone->name;

    // The zone was set up with the default records.
    expect(latestChange())
        ->kind->toBe(DnsChangeKind::ZoneCreated)
        ->user_id->toBeNull()
        ->and(latestChange()->afterRecords())->toHaveCount(3);

    $record = $hosting->addRecord($this->zone, $this->user, RecordInput::parse($zoneName, '@', DnsRecordType::TXT, 'hello', 300));
    $added = latestChange();

    // The TXT records at @ now share the new record's TTL: the SPF record's old TTL is kept for an undo.
    expect($added->kind)->toBe(DnsChangeKind::RecordAdded)
        ->and($added->user_id)->toBe($this->user->id)
        ->and(array_map(fn ($r) => "{$r->name} {$r->type->value} {$r->ttl} {$r->content}", $added->beforeRecords()))->toBe(['@ TXT 3600 "v=spf1 -all"'])
        ->and(array_map(fn ($r) => "{$r->name} {$r->type->value} {$r->ttl} {$r->content}", $added->afterRecords()))->toBe(['@ TXT 300 "hello"', '@ TXT 300 "v=spf1 -all"']);

    $hosting->updateRecord($record, $this->user, RecordInput::parse($zoneName, '@', DnsRecordType::TXT, 'hello again', 300));
    expect(latestChange())
        ->kind->toBe(DnsChangeKind::RecordChanged)
        ->and(latestChange()->beforeRecords()[0]->content)->toBe('"hello"')
        ->and(latestChange()->afterRecords()[0]->content)->toBe('"hello again"');

    $hosting->deleteRecord($record->refresh(), $this->user);
    expect(latestChange())
        ->kind->toBe(DnsChangeKind::RecordRemoved)
        ->and(latestChange()->afterRecords())->toBe([]);
});

it('undoes an added, a changed and a removed record exactly, TTLs included', function () {
    $hosting = app(DnsHosting::class);
    $history = app(DnsHistory::class);
    $zoneName = $this->zone->name;
    $start = historyZoneLines($this->zone);

    $record = $hosting->addRecord($this->zone, $this->user, RecordInput::parse($zoneName, '@', DnsRecordType::TXT, 'hello', 300));
    $history->undo(latestChange(), $this->user);

    expect(historyZoneLines($this->zone))->toBe($start)
        ->and(latestChange()->kind)->toBe(DnsChangeKind::ChangeUndone);

    $record = $hosting->addRecord($this->zone, $this->user, RecordInput::parse($zoneName, 'www', DnsRecordType::A, '192.0.2.1', 3600));
    $withWww = historyZoneLines($this->zone);
    $hosting->updateRecord($record, $this->user, RecordInput::parse($zoneName, 'www', DnsRecordType::A, '192.0.2.2', 300));
    $history->undo(latestChange(), $this->user);

    expect(historyZoneLines($this->zone))->toBe($withWww);

    $mx = DnsRecord::query()->where('type', 'MX')->sole();
    $hosting->deleteRecord($mx, $this->user);
    $removed = latestChange();
    $history->undo($removed, $this->user);

    expect(historyZoneLines($this->zone))->toBe($withWww)
        ->and($removed->refresh()->isUndone())->toBeTrue()
        ->and(AuditLog::query()->where('event', 'dns.change_undone')->count())->toBe(3);

    // An undo is a change of its own, so undoing it makes the change again.
    $history->undo(latestChange(), $this->user);

    expect(DnsRecord::query()->where('type', 'MX')->exists())->toBeFalse();

    expect(fn () => $history->undo($removed->refresh(), $this->user))->toThrow(ClientAreaProblem::class, 'That change has already been undone.');
});

it('refuses an undo the zone no longer allows, and says what is in the way', function () {
    $hosting = app(DnsHosting::class);
    $history = app(DnsHistory::class);
    $zoneName = $this->zone->name;

    $record = $hosting->addRecord($this->zone, $this->user, RecordInput::parse($zoneName, 'shop', DnsRecordType::A, '192.0.2.1', 3600));
    $hosting->deleteRecord($record, $this->user);
    $removal = latestChange();
    $hosting->addRecord($this->zone, $this->user, RecordInput::parse($zoneName, 'shop', DnsRecordType::CNAME, 'shops.example.net', 3600));

    expect(fn () => $history->undo($removal, $this->user))->toThrow(ClientAreaProblem::class, 'This can’t be undone any more');

    // Nothing left of a change: nothing to undo.
    $cname = DnsRecord::query()->where('type', 'CNAME')->sole();
    $added = DnsZoneChange::query()->where('kind', DnsChangeKind::RecordAdded->value)->latest('id')->firstOrFail();
    $hosting->deleteRecord($cname, $this->user);

    expect(fn () => $history->undo($added, $this->user))->toThrow(ClientAreaProblem::class, 'There is nothing left to undo');
});

it('keeps templates in the history, and undoing one there also undoes the application', function () {
    $applier = app(TemplateApplier::class);
    $application = $applier->apply($this->zone, $this->user, app(TemplateLibrary::class)->find('github-pages'), '', ['site' => 'someone']);
    $change = latestChange();

    expect($change->kind)->toBe(DnsChangeKind::TemplateApplied)
        ->and($change->details['service'] ?? null)->toBe('GitHub Pages')
        ->and($application->change()->first()?->id)->toBe($change->id);

    app(DnsHistory::class)->undo($change, $this->user);

    expect($application->refresh()->undone_at)->not->toBeNull()
        ->and(latestChange()->kind)->toBe(DnsChangeKind::TemplateUndone)
        ->and(AuditLog::query()->where('event', 'dns.template_undone')->exists())->toBeTrue();
});

it('forgets changes older than twelve months', function () {
    $this->travel(-13)->months();
    app(DnsHosting::class)->addRecord($this->zone, $this->user, RecordInput::parse($this->zone->name, 'old', DnsRecordType::A, '192.0.2.1', 3600));
    $this->travelBack();

    $before = DnsZoneChange::query()->count();

    $this->artisan('dns:prune-history')->assertSuccessful();

    expect(DnsZoneChange::query()->count())->toBe($before - 1)
        ->and(DnsZoneChange::query()->where('kind', DnsChangeKind::ZoneCreated->value)->exists())->toBeTrue();
});

it('shows the history with its undo to the people who may use it', function () {
    app(DnsHosting::class)->addRecord($this->zone, $this->user, RecordInput::parse($this->zone->name, 'www', DnsRecordType::A, '192.0.2.1', 3600));
    $change = latestChange();

    $this->actingAs($this->user)->get(route('account.domains.dns', $this->domain))->assertSee(route('account.domains.dns.history', $this->domain));

    $this->actingAs($this->user)->get(route('account.domains.dns.history', $this->domain))
        ->assertOk()
        ->assertSee('Record added')
        ->assertSee('192.0.2.1')
        ->assertSee('Zone set up with the default records')
        ->assertSee(route('account.domains.dns.history.undo', [$this->domain, $change]));

    $this->actingAs($this->user)->post(route('account.domains.dns.history.undo', [$this->domain, $change]))
        ->assertRedirect(route('account.domains.dns.history', $this->domain))
        ->assertSessionHasNoErrors();

    expect(DnsRecord::query()->where('name', 'www')->exists())->toBeFalse();

    $this->actingAs($this->user)->post(route('account.domains.dns.history.undo', [$this->domain, $change]))
        ->assertSessionHasErrorsIn('dnsHistory', ['undo']);

    // A billing member sees the history but can't undo; someone outside the account finds nothing.
    $undo = $this->zone->changes()->firstOrFail();
    [$billing] = northnameDnsDomain($this->registry, 'laskut.com', AccountRole::Billing);
    $billing->accounts()->attach($this->domain->account_id, ['role' => AccountRole::Billing->value]);

    $this->actingAs($billing)->get(route('account.domains.dns.history', $this->domain))
        ->assertOk()
        ->assertDontSee('Undo this change');

    $this->actingAs($billing)->post(route('account.domains.dns.history.undo', [$this->domain, $undo]))
        ->assertSessionHasErrorsIn('dnsHistory', ['undo']);

    expect($undo->refresh()->isUndone())->toBeFalse();

    [$stranger] = clientAreaDomain($this->registry, 'toinen.com');

    $this->actingAs($stranger)->get(route('account.domains.dns.history', $this->domain))->assertNotFound();
});
