<?php

use App\ClientArea\ClientAreaProblem;
use App\Dns\DomainConnect\TemplateImport;
use App\Dns\Records\RecordDraft;
use App\Dns\Records\RecordInput;
use App\Dns\Records\RecordRules;
use App\Dns\Templates\Template;
use App\Dns\Templates\TemplateApplier;
use App\Dns\Templates\TemplateLibrary;
use App\Dns\Templates\TemplatePlanner;
use App\Dns\Templates\TemplateProblem;
use App\Enums\AccountRole;
use App\Enums\DnsRecordType;
use App\Models\AuditLog;
use App\Models\DnsRecord;
use App\Models\DnsTemplateApplication;
use App\Models\DnsZone;
use App\Registry\BackendManager;
use App\Support\Brand;
use Illuminate\Support\Facades\Notification;

beforeEach(function () {
    storefrontCatalogue();
    $this->registry = app(BackendManager::class)->fake();
    $this->dns = fakeDns();
    Notification::fake();
});

dataset('built-in templates', function () {
    $ids = [];

    foreach (glob(dirname(__DIR__, 3).'/resources/dns-templates/*.json') ?: [] as $file) {
        if (basename($file) !== 'schema.json') {
            $ids[basename($file, '.json')] = [basename($file, '.json')];
        }
    }

    return $ids;
});

/**
 * Values a customer could give every variable of a built-in template: its example, else its default or first option.
 *
 * @return array<string, string>
 */
function templateExampleValues(Template $template): array
{
    $values = [];

    foreach ($template->variables as $name => $variable) {
        $values[$name] = $variable->example ?? $variable->default ?? ($variable->options[0] ?? 'example');
    }

    return $values;
}

/**
 * A zone's records as "name TYPE ttl content" lines, sorted.
 *
 * @return list<string>
 */
function zoneLines(DnsZone $zone): array
{
    $lines = $zone->records()->get()->map(fn (DnsRecord $record): string => "{$record->name} {$record->type->value} {$record->ttl} {$record->content}")->all();
    sort($lines);

    return array_values($lines);
}

function addZoneRecord(DnsZone $zone, string $name, DnsRecordType $type, string $value, int $ttl = 3600): void
{
    $draft = RecordInput::parse($zone->name, $name, $type, $value, $ttl);
    $zone->records()->create(['name' => $draft->name, 'type' => $draft->type, 'ttl' => $draft->ttl, 'content' => $draft->content]);
}

/**
 * Every record of the zone can sit beside the others, by the rules a record typed by hand must pass.
 */
function assertZoneFollowsRules(DnsZone $zone): void
{
    $records = $zone->records()->get()->map(fn (DnsRecord $record): RecordDraft => RecordDraft::fromRecord($record))->values()->all();

    foreach ($records as $index => $record) {
        $others = $records;
        unset($others[$index]);
        RecordRules::assertFits(array_values($others), $record, $zone->name);
    }

    expect(true)->toBeTrue();
}

it('keeps every built-in template in shape: its schema, Domain Connect’s, a file named after it, and variables it declares', function (string $serviceId) {
    $path = resource_path("dns-templates/{$serviceId}.json");
    $object = json_decode((string) file_get_contents($path), false, 64, JSON_THROW_ON_ERROR);

    expect(TemplateImport::schemaErrors($object, 'dns-templates/schema.json'))->toBe([]);

    // Domain Connect wants a provider in every template. The files name none: it is the shop itself (P75).
    $object->providerId = Brand::domain();
    $object->providerName = Brand::name();
    expect(TemplateImport::schemaErrors($object, 'domain-connect/template.schema.json'))->toBe([]);

    $template = app(TemplateLibrary::class)->find($serviceId);

    expect($template)->not->toBeNull()
        ->and($template->serviceId)->toBe($serviceId)
        ->and($template->category)->not->toBeNull()
        ->and($template->docsUrl)->toStartWith('https://');

    // Every variable the records use is declared, and every declared one is used.
    expect(array_diff($template->variableNames(), array_keys($template->variables)))->toBe([])
        ->and(array_diff(array_keys($template->variables), $template->variableNames()))->toBe([]);
})->with('built-in templates');

it('applies every built-in template to an empty zone and undoes it', function (string $serviceId) {
    [$user, , , $zone] = northnameDnsDomain($this->registry);
    $zone->records()->delete();
    $template = app(TemplateLibrary::class)->find($serviceId);
    $host = $template->hostRequired ? 'app' : '';
    $applier = app(TemplateApplier::class);

    $plan = $applier->plan($zone, $template, $host, templateExampleValues($template));

    expect($plan->adds)->not->toBe([])
        ->and($plan->removes)->toBe([]);

    $application = $applier->apply($zone, $user, $template, $host, templateExampleValues($template), null, $plan->fingerprint());

    expect(count(zoneLines($zone)))->toBe(count($plan->adds))
        ->and($application->addedRecords())->toEqual($plan->adds);
    assertZoneFollowsRules($zone);

    $applier->undo($application, $user);

    expect(zoneLines($zone))->toBe([])
        ->and($application->refresh()->undone_at)->not->toBeNull();
})->with('built-in templates');

it('applies every built-in template to a zone full of conflicts and undoes it exactly', function (string $serviceId) {
    [$user, , , $zone] = northnameDnsDomain($this->registry);
    $zone->records()->delete();
    $template = app(TemplateLibrary::class)->find($serviceId);
    $host = $template->hostRequired ? 'app' : '';
    $values = templateExampleValues($template);
    $applier = app(TemplateApplier::class);

    // What the template adds, to know where to put records in its way.
    $owners = array_unique(array_map(fn (RecordDraft $record): string => $record->name, $applier->plan($zone, $template, $host, $values)->adds));

    addZoneRecord($zone, '@', DnsRecordType::A, '192.0.2.10');
    addZoneRecord($zone, '@', DnsRecordType::AAAA, '2001:db8::10');
    addZoneRecord($zone, '@', DnsRecordType::MX, '10 old-mx.example.net');
    addZoneRecord($zone, '@', DnsRecordType::TXT, 'v=spf1 include:old.example.net -all');
    addZoneRecord($zone, '@', DnsRecordType::TXT, 'old-verification=abc');
    addZoneRecord($zone, '@', DnsRecordType::CAA, '0 issue "old-ca.example"');
    addZoneRecord($zone, 'www', DnsRecordType::CNAME, 'old-site.example.net');
    addZoneRecord($zone, '_dmarc', DnsRecordType::TXT, 'v=DMARC1; p=none;', 300);

    foreach ($owners as $owner) {
        if (! in_array($owner, ['@', 'www', '_dmarc'], true)) {
            addZoneRecord($zone, $owner, DnsRecordType::CNAME, 'old-target.example.net');
        }
    }

    $before = zoneLines($zone);
    $plan = $applier->plan($zone, $template, $host, $values);
    $application = $applier->apply($zone, $user, $template, $host, $values, null, $plan->fingerprint());
    $after = zoneLines($zone);

    foreach ($plan->adds as $record) {
        expect($after)->toContain("{$record->name} {$record->type->value} {$record->ttl} {$record->content}");
    }

    foreach ($plan->removes as $record) {
        expect($after)->not->toContain("{$record->name} {$record->type->value} {$record->ttl} {$record->content}");
    }

    assertZoneFollowsRules($zone);
    expect($application->removedRecords())->toEqual($plan->removes);

    $applier->undo($application, $user);

    expect(zoneLines($zone))->toBe($before);
})->with('built-in templates');

it('sets up Google Workspace on a new zone: its MX replaces “no email”, its sender joins SPF, DMARC stays', function () {
    [$user, , $domain, $zone] = northnameDnsDomain($this->registry);
    $template = app(TemplateLibrary::class)->find('google-workspace');

    $this->actingAs($user)->get(route('account.domains.dns.templates', $domain))
        ->assertOk()
        ->assertSee('Google Workspace')
        ->assertSee(route('account.domains.dns.templates.show', [$domain, 'google-workspace']));

    $this->actingAs($user)->get(route('account.domains.dns.templates.show', [$domain, 'google-workspace']))
        ->assertOk()
        ->assertSee('Verification code')
        ->assertSee('DKIM key');

    // Pasted with its prefix and quotes; no DKIM key yet, so its record is left out.
    $preview = $this->actingAs($user)->post(route('account.domains.dns.templates.preview', [$domain, 'google-workspace']), [
        'values' => ['verification' => '"google-site-verification=abc123XYZ"', 'dkimSelector' => 'google', 'dkim' => ''],
    ]);

    $preview->assertOk()
        ->assertSee('Changes to the zone')
        ->assertSee('1 smtp.google.com')
        ->assertSee('v=spf1 include:_spf.google.com ~all')
        ->assertSee('google-site-verification=abc123XYZ')
        ->assertDontSee('google._domainkey');

    $plan = app(TemplatePlanner::class)->plan($template, 'oma-nimi.com', $zone->records()->get()->map(fn (DnsRecord $record) => RecordDraft::fromRecord($record))->all(), '', [
        'verification' => '"google-site-verification=abc123XYZ"', 'dkimSelector' => 'google', 'dkim' => '',
    ]);

    $this->actingAs($user)->post(route('account.domains.dns.templates.apply', [$domain, 'google-workspace']), [
        'values' => $plan->values,
        'fingerprint' => $plan->fingerprint(),
    ])->assertRedirect(route('account.domains.dns', $domain))->assertSessionHasNoErrors();

    expect($this->dns->lines('oma-nimi.com'))->toBe([
        '@ MX 3600 1 smtp.google.com.',
        '@ NS 3600 ns1.northname.example.',
        '@ NS 3600 ns2.northname.example.',
        '@ TXT 3600 "google-site-verification=abc123XYZ"',
        '@ TXT 3600 "v=spf1 include:_spf.google.com ~all"',
        '_dmarc TXT 3600 "v=DMARC1; p=reject;"',
    ])->and(AuditLog::query()->where('event', 'dns.template_applied')->where('user_id', $user->id)->exists())->toBeTrue();

    $application = DnsTemplateApplication::query()->sole();

    $this->actingAs($user)->get(route('account.domains.dns', $domain))
        ->assertSee('Set up recently')
        ->assertSee('Google Workspace')
        ->assertSee(route('account.domains.dns.applications.undo', [$domain, $application]));

    // The DKIM key comes later: only its record is added, the rest is already there.
    $again = app(TemplateApplier::class)->plan($zone->refresh(), $template, '', [
        'verification' => 'abc123XYZ', 'dkim' => 'v=DKIM1; k=rsa;
            p=MIIBIjANBgkqhkiG9w0BAQEFAAOCAQ8AMIIBCgKCAQEAx0example',
    ]);

    expect(array_map(fn (RecordDraft $record): string => "{$record->name} {$record->content}", $again->adds))
        ->toBe(['google._domainkey "v=DKIM1; k=rsa; p=MIIBIjANBgkqhkiG9w0BAQEFAAOCAQ8AMIIBCgKCAQEAx0example"'])
        ->and($again->removes)->toBe([])
        ->and(count($again->unchanged))->toBe(3);

    // Undone: the zone is as it was.
    $this->actingAs($user)->post(route('account.domains.dns.applications.undo', [$domain, $application]))
        ->assertRedirect(route('account.domains.dns', $domain))
        ->assertSessionHasNoErrors();

    expect($this->dns->lines('oma-nimi.com'))->toBe([
        '@ MX 3600 0 .',
        '@ NS 3600 ns1.northname.example.',
        '@ NS 3600 ns2.northname.example.',
        '@ TXT 3600 "v=spf1 -all"',
        '_dmarc TXT 3600 "v=DMARC1; p=reject;"',
    ])->and(AuditLog::query()->where('event', 'dns.template_undone')->exists())->toBeTrue();

    $this->actingAs($user)->post(route('account.domains.dns.applications.undo', [$domain, $application]))
        ->assertSessionHasErrorsIn('dnsUndo', ['undo']);
});

it('replaces only the DMARC record, and merges SPF senders into the record already there', function () {
    [$user, , , $zone] = northnameDnsDomain($this->registry);
    addZoneRecord($zone, '_dmarc', DnsRecordType::TXT, 'v=spf1-looking text that stays');
    $library = app(TemplateLibrary::class);
    $applier = app(TemplateApplier::class);

    $applier->apply($zone, $user, $library->find('dmarc'), '', ['policy' => 'quarantine', 'report' => 'mailto:dmarc@oma-nimi.com']);
    $applier->apply($zone, $user, $library->find('spf'), '', ['rules' => 'include:_spf.google.com ip4:192.0.2.1']);

    expect(zoneLines($zone))->toBe([
        '@ MX 3600 0 .',
        '@ TXT 3600 "v=spf1 include:_spf.google.com ip4:192.0.2.1 ~all"',
        '_dmarc TXT 3600 "v=DMARC1; p=quarantine; rua=mailto:dmarc@oma-nimi.com"',
        '_dmarc TXT 3600 "v=spf1-looking text that stays"',
    ]);
});

it('explains values that can’t be used next to their fields', function () {
    [$user, , $domain] = northnameDnsDomain($this->registry);
    $show = route('account.domains.dns.templates.show', [$domain, 'dmarc']);

    $this->actingAs($user)->from($show)->post(route('account.domains.dns.templates.preview', [$domain, 'dmarc']), [
        'values' => ['policy' => 'quarantine', 'report' => 'not an address'],
    ])->assertRedirect($show)->assertSessionHasErrorsIn('dnsTemplate', ['values.report']);

    $this->actingAs($user)->from($show)->post(route('account.domains.dns.templates.preview', [$domain, 'dmarc']), [
        'values' => ['policy' => 'everything', 'report' => 'dmarc@example.com'],
    ])->assertSessionHasErrorsIn('dnsTemplate', ['values.policy']);

    // A template that goes on a name below the domain needs one.
    $this->actingAs($user)->from($show)->post(route('account.domains.dns.templates.preview', [$domain, 'substack']), [])
        ->assertSessionHasErrorsIn('dnsTemplate', ['host']);

    // The site's whole address is fine: only its name is kept.
    $plan = app(TemplatePlanner::class)->plan(app(TemplateLibrary::class)->find('netlify'), 'oma-nimi.com', [], '', ['site' => 'https://My-Site.netlify.app/']);

    expect(collect($plan->adds)->firstWhere('name', 'www')?->content)->toBe('my-site.netlify.app.');

    expect(fn () => app(TemplatePlanner::class)->plan(app(TemplateLibrary::class)->find('spf'), 'oma-nimi.com', [], '', ['rules' => 'include:ok.example -all']))
        ->toThrow(TemplateProblem::class);
});

it('puts a template on a name below the domain', function () {
    [$user, , , $zone] = northnameDnsDomain($this->registry);
    addZoneRecord($zone, 'blog', DnsRecordType::A, '192.0.2.20');

    app(TemplateApplier::class)->apply($zone, $user, app(TemplateLibrary::class)->find('substack'), 'blog.oma-nimi.com', []);

    expect(zoneLines($zone))->toContain('blog CNAME 3600 target.substack-custom-domains.com.')
        ->not->toContain('blog A 3600 192.0.2.20');
});

it('refuses a change it would have to make blindly: the zone changed after the preview', function () {
    [$user, , , $zone] = northnameDnsDomain($this->registry);
    $template = app(TemplateLibrary::class)->find('github-pages');
    $plan = app(TemplateApplier::class)->plan($zone, $template, '', ['site' => 'someone']);

    addZoneRecord($zone, '@', DnsRecordType::A, '192.0.2.99');

    expect(fn () => app(TemplateApplier::class)->apply($zone, $user, $template, '', ['site' => 'someone'], null, $plan->fingerprint()))
        ->toThrow(TemplateProblem::class, 'The zone changed after these changes were shown.');

    expect(DnsTemplateApplication::query()->count())->toBe(0);
});

it('undoes templates in reverse order when a later one replaced the same records', function () {
    [$user, , , $zone] = northnameDnsDomain($this->registry);
    $library = app(TemplateLibrary::class);
    $applier = app(TemplateApplier::class);
    $before = zoneLines($zone);

    $first = $applier->apply($zone, $user, $library->find('fastmail'), '', []);
    $second = $applier->apply($zone, $user, $library->find('migadu'), '', []);

    // Fastmail's SPF record was replaced by Migadu's merge, and its MX records by Migadu's.
    expect(fn () => $applier->undo($first, $user))->toThrow(ClientAreaProblem::class, 'This can’t be undone any more');

    $applier->undo($second, $user);
    $applier->undo($first->refresh(), $user);

    expect(zoneLines($zone))->toBe($before);
});

it('lets only owners and technical members apply templates, while everyone in the account can look', function () {
    [$user, , $domain] = northnameDnsDomain($this->registry, role: AccountRole::Billing);

    $this->actingAs($user)->get(route('account.domains.dns.templates.show', [$domain, 'github-pages']))->assertOk();

    $this->actingAs($user)->post(route('account.domains.dns.templates.preview', [$domain, 'github-pages']), ['values' => ['site' => 'someone']])
        ->assertOk()
        ->assertSee('Only the account’s owners and technical members can apply it', false)
        ->assertDontSee('Apply the changes');

    $this->actingAs($user)->from(route('account.domains.dns.templates.show', [$domain, 'github-pages']))
        ->post(route('account.domains.dns.templates.apply', [$domain, 'github-pages']), ['values' => ['site' => 'someone']])
        ->assertSessionHasErrorsIn('dnsTemplate', ['template']);

    expect(DnsTemplateApplication::query()->count())->toBe(0);

    // Someone outside the account finds nothing.
    [$stranger] = clientAreaDomain($this->registry, 'toinen.com');

    $this->actingAs($stranger)->get(route('account.domains.dns.templates', $domain))->assertNotFound();
});

it('shows the records to copy for a domain whose DNS is hosted elsewhere', function () {
    [$user, , $domain] = clientAreaDomain($this->registry);

    $this->actingAs($user)->get(route('account.domains.dns', $domain))
        ->assertSee(route('account.domains.dns.templates', $domain));

    $this->actingAs($user)->post(route('account.domains.dns.templates.preview', [$domain, 'google-workspace']), ['values' => ['verification' => 'abc']])
        ->assertOk()
        ->assertSee('Records to add where the DNS is hosted')
        ->assertSee('smtp.google.com')
        ->assertSee('v=spf1 include:_spf.google.com ~all')
        ->assertSee('don’t add a second one', false)
        ->assertDontSee('Apply the changes');

    $this->actingAs($user)->post(route('account.domains.dns.templates.apply', [$domain, 'google-workspace']), ['values' => ['verification' => 'abc']])
        ->assertNotFound();
});

it('uses the nearest TTL Northname offers, and one TTL for the records of one name and type', function () {
    expect(RecordInput::nearestTtl(600))->toBe(300)
        ->and(RecordInput::nearestTtl(1))->toBe(300)
        ->and(RecordInput::nearestTtl(7200))->toBe(3600)
        ->and(RecordInput::nearestTtl(9000))->toBe(14400)
        ->and(RecordInput::nearestTtl(10 ** 7))->toBe(86400);

    [, , , $zone] = northnameDnsDomain($this->registry);
    $zone->records()->delete();
    addZoneRecord($zone, '@', DnsRecordType::TXT, 'keep-me', 14400);

    $plan = app(TemplateApplier::class)->plan($zone, app(TemplateLibrary::class)->find('google-search-console'), '', ['verification' => 'abc']);

    // Joins the TXT records at @ that stay, so takes their TTL.
    expect($plan->adds[0]->ttl)->toBe(14400);
});

it('keeps Northname’s _domainconnect record out of customers’ hands', function () {
    [$user, , $domain] = northnameDnsDomain($this->registry);

    $this->actingAs($user)->post(route('account.domains.dns.records.store', $domain), [
        'name' => '_domainconnect', 'type' => 'TXT', 'value' => 'evil.example/api', 'ttl' => 3600,
    ])->assertSessionHasErrorsIn('dnsRecord', ['name']);

    expect(DnsRecord::query()->where('name', '_domainconnect')->exists())->toBeFalse();
});
