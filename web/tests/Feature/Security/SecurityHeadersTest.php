<?php

use App\Models\Account;
use App\Models\Domain;
use App\Models\User;
use App\Settings\SettingsRepository;
use Illuminate\Support\Facades\Vite;
use Illuminate\Testing\TestResponse;
use Livewire\Mechanisms\FrontendAssets\FrontendAssets;

/**
 * @return array<string, list<string>>
 */
function policyOf(TestResponse $response): array
{
    $policy = [];

    foreach (explode('; ', (string) $response->headers->get('Content-Security-Policy')) as $directive) {
        $words = explode(' ', $directive);
        $policy[(string) array_shift($words)] = $words;
    }

    return $policy;
}

it('lets a page run and load only what is ours, and nobody show it in a frame', function (string $page) {
    $response = $this->get($page);
    $policy = policyOf($response);
    $nonce = "'nonce-".Vite::cspNonce()."'";

    expect($policy['default-src'])->toBe(["'self'"])
        ->and($policy['script-src'])->toBe(["'self'", $nonce])
        ->and($policy['style-src'])->toBe(["'self'", $nonce])
        ->and($policy['connect-src'])->toBe(["'self'"])
        ->and($policy['form-action'])->toBe(["'self'"])
        ->and($policy['object-src'])->toBe(["'none'"])
        ->and($policy['frame-ancestors'])->toBe(["'none'"]);
    $response->assertHeader('Permissions-Policy')->assertHeaderMissing('Cross-Origin-Opener-Policy');
    // Livewire's build that needs no eval, and every style in the page carries the number.
    expect(preg_match_all('/<style(?![^>]*nonce="'.preg_quote((string) Vite::cspNonce(), '/').'")/', (string) $response->getContent()))->toBe(0);
})->with(['/en', '/en/cart', '/login', '/en/no-such-page']);

it('gives every page a number of its own', function () {
    $first = policyOf($this->get('/en'))['script-src'];

    expect(policyOf($this->get('/en'))['script-src'])->not->toBe($first);
});

it('gives the storefront Livewire’s build without eval, and the admin the other', function () {
    $script = function (string $page): array {
        $this->get($page)->assertOk();
        preg_match('/src="([^"]*\.js\?id=[^"]*)"/', FrontendAssets::js([]), $found);

        return $found;
    };
    $strict = $script('/en');
    $loose = $script('/admin/login');

    expect($strict[1])->toEndWith('-csp')->and($loose[1])->not->toEndWith('-csp');

    // One address for both: what it hands out follows the end of the address, not where the last page was.
    $this->get(html_entity_decode($loose[1]))->assertOk();
    expect(config('livewire.csp_safe'))->toBeFalse();
    $this->get(html_entity_decode($strict[1]))->assertOk();
    expect(config('livewire.csp_safe'))->toBeTrue();
});

it('lets scripts in the page run in the admin, but load and send nothing elsewhere', function () {
    $response = $this->get('/admin/login');
    $policy = policyOf($response);

    expect($policy['script-src'])->toBe(["'self'", "'unsafe-inline'", "'unsafe-eval'"])
        ->and($policy['connect-src'])->toBe(["'self'"])
        ->and($policy['form-action'])->toBe(["'self'"])
        ->and($policy['frame-ancestors'])->toBe(["'none'"]);
    // Browsers take this one over HTTPS only, and a shop without a domain has none.
    $response->assertHeaderMissing('Cross-Origin-Opener-Policy');
    $this->get('https://localhost/admin/login')->assertHeader('Cross-Origin-Opener-Policy', 'same-origin');
});

it('lets the reader’s browser ask a registry on the WHOIS page only', function () {
    expect(policyOf($this->get('/en/tools/whois'))['connect-src'])->toBe(["'self'", 'https:'])
        ->and(policyOf($this->get('/en/tools/dns'))['connect-src'])->toBe(["'self'"]);
});

it('lets paying lead to the payment services that are set up', function () {
    $user = User::factory()->create();
    $account = Account::factory()->hasAttached($user, ['role' => 'owner'])->create();
    $domain = Domain::factory()->for($account)->create();
    $this->actingAs($user);

    expect(policyOf($this->get("/account/domains/{$domain->name}"))['form-action'])->toBe(["'self'"]);

    app(SettingsRepository::class)->set('payments', 'paypal_client_id', 'client', null);
    app(SettingsRepository::class)->set('payments', 'btcpay_url', 'https://pay.example.org:8443/', null);

    expect(policyOf($this->get("/account/domains/{$domain->name}"))['form-action'])->toBe(["'self'", 'https://*.paypal.com', 'https://pay.example.org:8443'])
        ->and(policyOf($this->get('/en'))['form-action'])->toBe(["'self'"]);
});

it('leaves what is no page alone', function () {
    $this->getJson('/api/v1/openapi.json')->assertOk()->assertHeaderMissing('Content-Security-Policy');
});

it('shows an error in the reader’s language, with styles the policy lets through', function () {
    $this->get('/fi/ei-ole')->assertNotFound()
        ->assertSee('Tällaista sivua ei ole.')
        ->assertSee('nonce="'.Vite::cspNonce().'"', false)
        ->assertSee('<html lang="fi">', false);
});
