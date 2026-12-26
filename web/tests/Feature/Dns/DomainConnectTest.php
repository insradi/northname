<?php

use App\Dns\DomainConnect\FakeTxtLookup;
use App\Dns\DomainConnect\SignatureVerifier;
use App\Dns\DomainConnect\TemplateImport;
use App\Dns\DomainConnect\TxtLookup;
use App\Dns\Templates\TemplateApplier;
use App\Enums\AccountRole;
use App\Enums\DomainConnectTemplateStatus;
use App\Models\AuditLog;
use App\Models\DnsTemplateApplication;
use App\Models\DomainConnectTemplate;
use App\Models\User;
use App\Registry\BackendManager;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;

beforeEach(function () {
    storefrontCatalogue();
    $this->registry = app(BackendManager::class)->fake();
    $this->dns = fakeDns();
    Notification::fake();

    config()->set('northname.dns.domain_connect.enabled', true);
    config()->set('northname.dns.domain_connect.api_url', 'https://northname.test/domainconnect');
    config()->set('northname.dns.domain_connect.sync_ux_url', 'https://northname.test/account/domain-connect');

    $this->txt = new FakeTxtLookup;
    app()->instance(TxtLookup::class, $this->txt);
    $this->staff = User::factory()->staff()->create();
});

/**
 * A Domain Connect template for tests, written here: the templates of Domain-Connect/Templates carry no licence.
 * An override of null leaves that field out.
 *
 * @param  array<string, mixed>  $overrides
 */
function exampleServiceTemplate(array $overrides = []): string
{
    return (string) json_encode(array_filter(array_merge([
        'providerId' => 'example-service.test',
        'providerName' => 'Example Service',
        'serviceId' => 'website',
        'serviceName' => 'Example Website',
        'version' => 3,
        'logoUrl' => 'https://example-service.test/logo.png',
        'description' => 'Points the domain at Example Service.',
        'syncRedirectDomain' => 'example-service.test',
        'records' => [
            ['type' => 'A', 'host' => '@', 'pointsTo' => '%ip%', 'ttl' => 600],
            ['type' => 'CNAME', 'host' => 'www', 'pointsTo' => '@', 'ttl' => '600'],
            ['type' => 'TXT', 'host' => '@', 'data' => 'example-verification=%code%', 'ttl' => 600, 'txtConflictMatchingMode' => 'Prefix', 'txtConflictMatchingPrefix' => 'example-verification='],
            ['type' => 'SPFM', 'host' => '@', 'spfRules' => 'include:spf.example-service.test'],
            ['type' => 'MX', 'host' => '@', 'pointsTo' => 'mx.example-service.test', 'priority' => 10, 'ttl' => 600, 'groupId' => 'mail'],
        ],
    ], $overrides), fn (mixed $value): bool => $value !== null), JSON_UNESCAPED_SLASHES);
}

function approvedTemplate(User $staff, array $overrides = []): DomainConnectTemplate
{
    $import = app(TemplateImport::class);
    $record = $import->import(null, exampleServiceTemplate($overrides), $staff);
    $import->approve($record, $staff);

    return $record->refresh();
}

function applyUrl(string $query, string $provider = 'example-service.test', string $service = 'website'): string
{
    return route('domain-connect.apply', ['providerId' => $provider, 'serviceId' => $service]).'?'.$query;
}

/**
 * A key pair for signing links; the public key is published under `_dck1.keys.example-service.test` in two parts,
 * out of order, as a service may split it.
 */
function signingKey(FakeTxtLookup $txt): OpenSSLAsymmetricKey
{
    $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    $details = openssl_pkey_get_details($key);
    $der = str_replace(['-----BEGIN PUBLIC KEY-----', '-----END PUBLIC KEY-----', "\n"], '', $details['key']);
    $half = intdiv(strlen($der), 2);

    $txt->set('_dck1.keys.example-service.test', ['p=2,a=RS256,d='.substr($der, $half), 'p=1,a=RS256,d='.substr($der, 0, $half)]);

    return $key;
}

function signedQuery(string $query, OpenSSLAsymmetricKey $key): string
{
    openssl_sign($query, $signature, $key, OPENSSL_ALGO_SHA256);

    return $query.'&sig='.rawurlencode(base64_encode($signature)).'&key=_dck1';
}

it('publishes _domainconnect in every zone, pointing at Northname’s API', function () {
    northnameDnsDomain($this->registry);

    expect($this->dns->lines('oma-nimi.com'))->toContain('_domainconnect TXT 3600 "northname.test/domainconnect"');
});

it('answers a hosted domain’s settings for anyone, and nothing for other domains', function () {
    northnameDnsDomain($this->registry);

    $this->getJson('/domainconnect/v2/oma-nimi.com/settings')
        ->assertOk()
        ->assertHeader('Access-Control-Allow-Origin', '*')
        ->assertExactJson([
            'providerId' => 'northname.example',
            'providerName' => 'Northname',
            'providerDisplayName' => 'Northname',
            'urlSyncUX' => 'https://northname.test/account/domain-connect',
            'urlAPI' => 'https://northname.test/domainconnect',
            'width' => 750,
            'height' => 750,
            'urlControlPanel' => config('northname.dns.domain_connect.control_panel_url'),
            'nameServers' => ['ns1.northname.example', 'ns2.northname.example'],
        ]);

    $this->getJson('/domainconnect/v2/elsewhere.com/settings')->assertNotFound();
    $this->getJson('/domainconnect/v2/localhost/settings')->assertNotFound();

    config()->set('northname.dns.domain_connect.enabled', false);
    $this->getJson('/domainconnect/v2/oma-nimi.com/settings')->assertNotFound();
});

it('says which templates are supported: only approved ones', function () {
    $this->getJson('/domainconnect/v2/domainTemplates/providers/example-service.test/services/website')->assertNotFound();

    $record = app(TemplateImport::class)->import(null, exampleServiceTemplate(), $this->staff);

    expect($record->status)->toBe(DomainConnectTemplateStatus::Pending);
    $this->getJson('/domainconnect/v2/domainTemplates/providers/example-service.test/services/website')->assertNotFound();

    app(TemplateImport::class)->approve($record, $this->staff);

    $this->getJson('/domainconnect/v2/domainTemplates/providers/Example-Service.test/services/WEBSITE')
        ->assertOk()
        ->assertHeader('Access-Control-Allow-Origin', '*')
        ->assertExactJson(['version' => 3]);

    expect(AuditLog::query()->where('event', 'domain_connect.template_imported')->exists())->toBeTrue()
        ->and(AuditLog::query()->where('event', 'domain_connect.template_approved')->exists())->toBeTrue();

    app(TemplateImport::class)->disable($record->refresh(), $this->staff);
    $this->getJson('/domainconnect/v2/domainTemplates/providers/example-service.test/services/website')->assertNotFound();
});

it('imports only templates that pass the schema and that Northname DNS can publish, from a fixed commit', function () {
    $import = app(TemplateImport::class);

    expect(fn () => $import->import(null, '{"providerId": "x"', $this->staff))->toThrow(RuntimeException::class, 'not valid JSON')
        ->and(fn () => $import->import(null, '{"providerId": "x", "serviceId": "y"}', $this->staff))->toThrow(RuntimeException::class, 'schema')
        ->and(fn () => $import->import(null, exampleServiceTemplate(['records' => [['type' => 'REDIR301', 'host' => '@', 'target' => 'https://x.example']]]), $this->staff))
        ->toThrow(RuntimeException::class, 'REDIR301')
        ->and(fn () => $import->import(null, exampleServiceTemplate(['syncBlock' => true]), $this->staff))->toThrow(RuntimeException::class, 'syncBlock')
        ->and(fn () => $import->import('https://raw.githubusercontent.com/Domain-Connect/Templates/master/example-service.test.website.json', null, $this->staff))
        ->toThrow(RuntimeException::class, 'fixed commit');

    $url = 'https://raw.githubusercontent.com/Domain-Connect/Templates/'.str_repeat('ab12', 10).'/example-service.test.website.json';
    Http::fake([$url => Http::response(exampleServiceTemplate())]);

    $record = $import->import($url, null, $this->staff);

    expect($record->getAttribute('source_url'))->toBe($url)
        ->and($record->getAttribute('sha256'))->toBe(hash('sha256', exampleServiceTemplate()))
        ->and(DomainConnectTemplate::query()->count())->toBe(1);

    // Imported again: replaced, and waiting for approval again.
    $import->approve($record, $this->staff);
    $import->import(null, exampleServiceTemplate(['version' => 4]), $this->staff);

    expect(DomainConnectTemplate::query()->sole())
        ->status->toBe(DomainConnectTemplateStatus::Pending)
        ->version->toBe(4);
});

it('applies a service’s template once the customer agrees, and sends them back with its state', function () {
    [$user, , $domain, $zone] = northnameDnsDomain($this->registry);
    approvedTemplate($this->staff);
    $query = 'domain=oma-nimi.com&ip=192.0.2.44&code=abc123&redirect_uri='.rawurlencode('https://app.example-service.test/done?x=1').'&state=st4te';

    $this->actingAs($user)->get(applyUrl($query))
        ->assertOk()
        ->assertSee('Connect Example Website to oma-nimi.com')
        ->assertSee('192.0.2.44')
        ->assertSee('example-verification=abc123')
        ->assertSee('v=spf1 include:spf.example-service.test ~all')
        ->assertSee('mx.example-service.test');

    $plan = app(TemplateApplier::class)->plan($zone, DomainConnectTemplate::query()->sole()->toTemplate(), '', ['ip' => '192.0.2.44', 'code' => 'abc123']);

    $this->actingAs($user)->post(applyUrl($query), ['decision' => 'apply', 'fingerprint' => $plan->fingerprint()])
        ->assertRedirect('https://app.example-service.test/done?x=1&state=st4te');

    expect($this->dns->lines('oma-nimi.com'))->toBe([
        '@ A 300 192.0.2.44',
        '@ MX 300 10 mx.example-service.test.',
        '@ NS 3600 ns1.northname.example.',
        '@ NS 3600 ns2.northname.example.',
        '@ TXT 300 "example-verification=abc123"',
        '@ TXT 300 "v=spf1 include:spf.example-service.test ~all"',
        '_dmarc TXT 3600 "v=DMARC1; p=reject;"',
        '_domainconnect TXT 3600 "northname.test/domainconnect"',
        'www CNAME 300 oma-nimi.com.',
    ]);

    $application = DnsTemplateApplication::query()->sole();

    expect($application->getAttribute('source'))->toBe('domain_connect')
        ->and($application->templateKey())->toBe('example-service.test/website')
        ->and($application->variables)->toBe(['ip' => '192.0.2.44', 'code' => 'abc123']);

    // The DNS page offers the undo, like any template.
    $this->actingAs($user)->get(route('account.domains.dns', $domain))->assertSee('Example Website');
});

it('applies only the groups the service asks for', function () {
    [$user, , , $zone] = northnameDnsDomain($this->registry);
    $template = approvedTemplate($this->staff)->toTemplate();
    $plan = app(TemplateApplier::class)->plan($zone, $template, '', [], ['mail']);

    // Without the fingerprint of what was shown, nothing is applied.
    $this->actingAs($user)->post(applyUrl('domain=oma-nimi.com&groupId=mail'), ['decision' => 'apply'])
        ->assertRedirect(applyUrl('domain=oma-nimi.com&groupId=mail'))
        ->assertSessionHasErrorsIn('domainConnect', ['apply']);

    $this->actingAs($user)->post(applyUrl('domain=oma-nimi.com&groupId=mail'), ['decision' => 'apply', 'fingerprint' => $plan->fingerprint()])
        ->assertRedirect(route('account.domains.dns', 'oma-nimi.com'));

    expect(DnsTemplateApplication::query()->sole()->addedRecords())->toHaveCount(1)
        ->and($zone->records()->where('type', 'MX')->pluck('content')->all())->toBe(['10 mx.example-service.test.']);
});

it('sends the customer back with user_cancel when they say no, and changes nothing', function () {
    [$user] = northnameDnsDomain($this->registry);
    approvedTemplate($this->staff);
    $query = 'domain=oma-nimi.com&ip=192.0.2.44&code=abc&redirect_uri='.rawurlencode('https://example-service.test/back').'&state=s1';

    $this->actingAs($user)->post(applyUrl($query), ['decision' => 'cancel'])
        ->assertRedirect('https://example-service.test/back?error=access_denied&error_description=user_cancel&state=s1');

    expect(DnsTemplateApplication::query()->count())->toBe(0)
        ->and(AuditLog::query()->where('event', 'dns.domain_connect_declined')->exists())->toBeTrue();
});

it('stops links it can’t trust or follow, and never sends anyone to an address the template doesn’t allow', function () {
    [$user] = northnameDnsDomain($this->registry);
    [$billing, , $billingDomain] = northnameDnsDomain($this->registry, 'laskut.com', AccountRole::Billing);

    // Not approved yet.
    app(TemplateImport::class)->import(null, exampleServiceTemplate(), $this->staff);
    $this->actingAs($user)->get(applyUrl('domain=oma-nimi.com&ip=192.0.2.1&code=a'))
        ->assertOk()->assertSee('Nothing was changed')->assertSee('doesn’t support this service', false);

    app(TemplateImport::class)->approve(DomainConnectTemplate::query()->sole(), $this->staff);

    // An address outside syncRedirectDomain, on an unsigned link.
    $this->actingAs($user)->get(applyUrl('domain=oma-nimi.com&ip=192.0.2.1&code=a&redirect_uri='.rawurlencode('https://evil.example/steal')))
        ->assertOk()->assertSee('hasn’t registered', false)->assertDontSee('href="https://evil.example', false);

    // Someone else's domain: the customer is offered the way back, with access_denied.
    $this->actingAs($user)->get(applyUrl('domain=laskut.com&ip=192.0.2.1&code=a&redirect_uri='.rawurlencode('https://example-service.test/back')))
        ->assertOk()
        ->assertSee('isn’t in your Northname accounts', false)
        ->assertSee('https://example-service.test/back?error=access_denied&amp;error_description=domain_not_found', false);

    // A billing member may not change DNS.
    $this->actingAs($billing)->get(applyUrl('domain=laskut.com&ip=192.0.2.1&code=a'))
        ->assertOk()->assertSee('Only the account’s owners and technical members can do this.', false);

    // A value the service forgot.
    $this->actingAs($user)->get(applyUrl('domain=oma-nimi.com&ip=192.0.2.1'))
        ->assertOk()->assertSee('has no value for code', false);

    // A record that can't be made.
    $this->actingAs($user)->get(applyUrl('domain=oma-nimi.com&ip=not-an-ip&code=a'))
        ->assertOk()->assertSee('can’t be made in the zone', false);

    expect(DnsTemplateApplication::query()->count())->toBe(0)
        ->and($billingDomain->refresh()->dnsZone()->first()->records()->count())->toBe(3);
});

it('checks the signature of a template that must be signed, over the parameters in the service’s order', function () {
    [$user] = northnameDnsDomain($this->registry);
    $key = signingKey($this->txt);
    approvedTemplate($this->staff, ['syncPubKeyDomain' => 'keys.example-service.test', 'syncRedirectDomain' => null]);

    // Signed: any https address may be returned to.
    $query = 'domain=oma-nimi.com&ip=192.0.2.8&code=zz&redirect_uri='.rawurlencode('https://partner.example/done').'&state=a%2Bb';
    $url = applyUrl(signedQuery($query, $key));

    $this->actingAs($user)->get($url)->assertOk()->assertSee('Connect Example Website');
    $this->actingAs($user)->post($url, ['decision' => 'cancel'])
        ->assertRedirect('https://partner.example/done?error=access_denied&error_description=user_cancel&state=a%2Bb');

    // Unsigned, tampered with, or signed with another key: stopped.
    $this->actingAs($user)->get(applyUrl($query))->assertSee('isn’t signed as it should be', false);
    $this->actingAs($user)->get(applyUrl(str_replace('ip=192.0.2.8', 'ip=203.0.113.66', signedQuery($query, $key))))->assertSee('isn’t signed as it should be', false);

    $other = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
    $this->actingAs($user)->get(applyUrl(signedQuery($query, $other)))->assertSee('isn’t signed as it should be', false);

    // The same parameters in another order are another link.
    expect(SignatureVerifier::signedPart('b=2&sig=x&a=1&key=k'))->toBe('b=2&a=1');
});

it('sends a guest to sign in and back to the exact link, parameter order and all', function () {
    northnameDnsDomain($this->registry);
    approvedTemplate($this->staff);
    $url = applyUrl('state=z&domain=oma-nimi.com&code=b&ip=192.0.2.1');

    $this->get($url)->assertRedirect(route('login'));

    expect(session('url.intended'))->toBe($url);
});
