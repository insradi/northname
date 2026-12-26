<?php

use App\Dns\DnsZones;
use App\Enums\RegistryBackend;
use App\Legal\LegalPdf;
use App\Models\Tld;
use App\Monitoring\Monitor;
use App\Registry\BackendManager;
use App\Settings\Groups\EmailSettings;
use App\Support\Brand;
use App\Support\Localization\BrandTranslator;
use Illuminate\Support\Facades\Notification;

// The team page asks for the password first (P51).
beforeEach(fn () => $this->withSession(['auth.password_confirmed_at' => time()]));

/*
 * The software as somebody else runs it (P75). Their name, domain and country come from their infra/hosts.conf
 * (tests/Fixtures/another-shop.conf), and their customers must find nothing of Northname's in what they read.
 */

beforeEach(function () {
    asAnotherShop();
    storefrontCatalogue();
    $this->registry = app(BackendManager::class)->fake();
    $this->dns = fakeDns();
    Notification::fake();
});

it('shows visitors its own name on every public page, in each language', function (string $locale) {
    foreach (['home', 'prices', 'domain-rules', 'legal.terms', 'legal.refunds', 'legal.privacy', 'legal.cookies', 'legal.abuse', 'legal.contact', 'withdraw', 'support.create', 'abuse.create', 'cart'] as $page) {
        $html = (string) $this->get(route($page, ['locale' => $locale]))->assertOk()->getContent();

        expect($html)->toContain('Esimerkki Domains')
            ->and(tracesOfNorthname($html))->toBe([], "{$page} in {$locale}");
    }
})->with(['en', 'fi', 'sv']);

it('shows its own name where people sign in', function (string $path) {
    $html = (string) $this->get($path)->assertOk()->getContent();

    expect($html)->toContain('Esimerkki Domains')->and(tracesOfNorthname($html))->toBe([]);
})->with(['/login', '/register', '/forgot-password']);

it('shows customers its own name and nameservers in the client area', function () {
    [$user, , $domain] = northnameDnsDomain($this->registry);
    // The security page asks for the password first.
    $this->actingAs($user)->withSession(['auth.password_confirmed_at' => time()]);
    $pages = [
        '/account', '/account/domains', '/account/orders', '/account/credit', '/account/profile', '/account/team', '/account/invoices',
        '/account/billing', '/account/privacy', '/account/support', '/account/support/new', '/account/holders', '/account/security', '/account/api',
        "/account/domains/{$domain->name}", "/account/domains/{$domain->name}/dns", "/account/domains/{$domain->name}/dns/history",
        "/account/domains/{$domain->name}/dns/templates", "/account/domains/{$domain->name}/dns/templates/no-email",
    ];

    foreach ($pages as $page) {
        $response = $this->get($page);
        expect($response->status())->toBe(200, $page)
            ->and(tracesOfNorthname((string) $response->getContent()))->toBe([], $page);
    }

    $this->get("/account/domains/{$domain->name}/dns")
        ->assertSee('Esimerkki Domains DNS')
        ->assertSee('ns1.esimerkki.example')
        ->assertSee('ns2.esimerkki.example');
});

it('publishes zones with its own nameservers, and tells services its own name', function () {
    config()->set('northname.dns.domain_connect.enabled', true);
    [, , $domain] = northnameDnsDomain($this->registry);

    expect(DnsZones::nameservers())->toBe(['ns1.esimerkki.example', 'ns2.esimerkki.example'])
        ->and(config('northname.dns.powerdns.soa_hostmaster'))->toBe('hostmaster.esimerkki.example')
        ->and(config('northname.dns.reserved_zones'))->toContain('esimerkki.example')
        ->and(tracesOfNorthname((string) json_encode(config('northname.own_renewals.tls_hosts'))))->toBe([])
        ->and(array_keys(config('northname.monitoring.websites')))->toBe(['https://esimerkki.example/up', 'https://staging.esimerkki.example/up']);

    $answer = $this->getJson("/domainconnect/v2/{$domain->name}/settings")
        ->assertOk()
        ->assertJson(['providerId' => 'esimerkki.example', 'providerName' => 'Esimerkki Domains']);

    expect(tracesOfNorthname((string) $answer->getContent()))->toBe([]);
});

it('puts its own name on the PDF of the terms, on downloads and on the emails it sends', function () {
    expect(app(LegalPdf::class)->fileName())->toStartWith('esimerkki-domains-')
        ->and(app(LegalPdf::class)->render('fi'))->toStartWith('%PDF')
        ->and(Brand::fileName('data.json'))->toBe('esimerkki-domains-data.json')
        ->and(app(EmailSettings::class)->value('from_address'))->toBe('noreply@esimerkki.example')
        ->and(app(EmailSettings::class)->value('from_name'))->toBe('Esimerkki Domains');
});

it('joins the name to the next word the way each language does', function () {
    expect(app('translator'))->toBeInstanceOf(BrandTranslator::class)
        ->and(__('Your :brand order :number', ['number' => '1A2B'], 'en'))->toBe('Your Esimerkki Domains order 1A2B')
        // Asked for by name, whatever language the page is in.
        ->and(__('Your :brand order :number', ['number' => '1A2B'], 'fi'))->toBe('Esimerkki Domains -tilauksesi 1A2B');

    // Finnish has a space before the hyphen when the first part has several words, and none when it has one.
    app()->setLocale('fi');
    expect(__('Your :brand order :number', ['number' => '1A2B']))->toBe('Esimerkki Domains -tilauksesi 1A2B');
    config()->set('northname.shop.name', 'Esimerkki');
    expect(__('Your :brand order :number', ['number' => '1A2B']))->toBe('Esimerkki-tilauksesi 1A2B');
});

it('says it is a registrar only for the endings it registers itself', function () {
    $this->get('/en')->assertOk()
        ->assertSee('Esimerkki Domains registers .fi and .ax directly with the registry.')
        ->assertSee('Registrar for .fi and .ax · Estonia');

    Tld::query()->where('backend', RegistryBackend::AxManual)->update(['is_active' => false]);
    $this->get('/en')->assertOk()->assertSee('registers .fi directly with the registry.')->assertDontSee('Mariehamn');

    Tld::query()->where('backend', RegistryBackend::FiEpp)->update(['is_active' => false]);
    $this->get('/en')->assertOk()
        ->assertSee('Esimerkki Domains registers domains through established wholesale partners.')
        ->assertDontSee('Two ways a domain reaches the registry.')
        ->assertDontSee('Registrar for');
    $this->get('/en/domain-rules')->assertOk()
        ->assertDontSee('Traficom. ')
        ->assertSee('For the other endings the registrar is Dynadot, with Esimerkki Domains as its reseller.');
});

it('watches no EPP worker where there is none', function () {
    $keys = array_map(fn ($check): string => $check->key(), Monitor::checks());

    expect($keys)->not->toContain('node')
        ->and($keys)->not->toContain('epp')
        ->and($keys)->not->toContain('wireguard')
        ->and($keys)->toContain('disk');

    config()->set('northname.node_api.in_use', true);
    expect(array_map(fn ($check): string => $check->key(), Monitor::checks()))->toContain('node', 'epp');
});

it('refuses a hosts file that names no domain, rather than guess one', function () {
    $file = tempnam(sys_get_temp_dir(), 'hosts');
    file_put_contents($file, "SERVER_V4=192.0.2.10\nSHOP_DOMAIN=\n");

    try {
        expect(fn () => asAnotherShop($file))->toThrow(RuntimeException::class, 'has no SHOP_DOMAIN');
    } finally {
        unlink($file);
    }
});
