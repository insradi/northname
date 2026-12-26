<?php

use App\Filament\InitialsAvatarProvider;
use App\Filament\NorthnameColors;
use App\Filament\Resources\Accounts\AccountResource;
use App\Filament\Resources\Domains\DomainResource;
use App\Filament\Resources\Orders\OrderResource;
use App\Filament\Resources\PaymentRequests\PaymentRequestResource;
use App\Filament\Resources\Payments\PaymentResource;
use App\Filament\Resources\RegistryOperations\RegistryOperationResource;
use App\Models\Account;
use App\Models\Domain;
use App\Models\Order;
use App\Models\Payment;
use App\Models\PaymentRequest;
use App\Models\RegistryOperation;
use App\Models\User;
use App\Notifications\OrderPlaced;
use App\Support\Audit;
use Filament\Facades\Filament;
use Filament\Support\Enums\FontFamily;
use Filament\Support\View\Components\ButtonComponent;
use Filament\Tables\Columns\TextColumn;
use Illuminate\Support\Facades\Http;

/*
 * P45: every admin page is in Northname's theme, light and dark, and loads nothing from another host: no font
 * service, no avatar service, no CDN.
 */

/**
 * Every stylesheet, script, font, image or frame the page would fetch from a host other than this site.
 *
 * @return list<string>
 */
function thirdPartyLoads(string $html): array
{
    $ours = parse_url((string) config('app.url'), PHP_URL_HOST);
    $urls = [];

    preg_match_all('/<(?:link|script|img|iframe|source|audio|video|embed|object)\b[^>]*?\s(?:src|href|srcset|data)=(["\'])(.*?)\1/is', $html, $tags);
    preg_match_all('/url\(\s*(["\']?)(.*?)\1\s*\)/i', $html, $styles);

    foreach ([...$tags[2], ...$styles[2]] as $url) {
        $url = html_entity_decode(trim($url));

        if (preg_match('#^(https?:)?//#i', $url) === 1 && parse_url(str_starts_with($url, '//') ? 'https:'.$url : $url, PHP_URL_HOST) !== $ours) {
            $urls[] = $url;
        }
    }

    return $urls;
}

function expectNorthnameAdminPage(string $html, string $page): void
{
    expect(thirdPartyLoads($html))->toBe([], "{$page} loads from another host")
        ->and($html)->not->toContain('fonts.bunny.net')
        ->and($html)->not->toContain('fonts.googleapis.com')
        ->and($html)->not->toContain('ui-avatars.com')
        // The theme, and its fonts from this site.
        ->and($html)->toContain('/build/assets/theme-')
        ->and($html)->toContain("--font-family: 'Hanken Grotesk'")
        ->and($html)->toContain('font-family: "Familjen Grotesk"');
}

beforeEach(function () {
    Http::preventStrayRequests();
    $this->staff = User::factory()->staff()->withAppAuthentication()->create(['name' => 'Maija Meikäläinen']);
    $this->actingAs($this->staff);
    Filament::setCurrentPanel(Filament::getPanel('admin'));
});

it('serves every list and page of the admin in the theme, with dark mode, and nothing from another host', function () {
    // Its page is only there where there is a box (P60).
    config()->set('northname.service_box.in_use', true);
    $panel = Filament::getPanel('admin');
    $urls = [];

    foreach ($panel->getResources() as $resource) {
        if ($resource::hasPage('index')) {
            $urls[$resource] = $resource::getUrl('index');
        }
    }

    foreach ($panel->getPages() as $page) {
        $urls[$page] = $page::getUrl();
    }

    expect(count($urls))->toBeGreaterThan(20);

    foreach ($urls as $name => $url) {
        $html = (string) $this->get($url)->assertOk()->getContent();

        expectNorthnameAdminPage($html, $name);
    }

    // Light, dark or the system's choice, in the user menu.
    expect((string) $this->get('/admin')->getContent())->toContain('fi-theme-switcher')
        // The avatar is drawn here, never fetched.
        ->and((string) $this->get('/admin')->getContent())->toContain('data:image/svg+xml;base64,');
});

it('lays out orders, payments, payment requests, accounts and domains in sections with their audit trail', function () {
    $account = Account::factory()->create(['name' => 'Osioitu Oy']);
    $order = Order::factory()->for($account)->create(['total_cents' => 1599]);
    $order->agreements()->create(['key' => 'start_now', 'version' => '2026-12-22', 'url' => 'https://northname.example/en/refunds#withdrawal', 'accepted_at' => now()]);
    $request = PaymentRequest::create(['account_id' => $account->id, 'order_id' => $order->id, 'gateway' => 'bank_transfer', 'status' => 'open', 'amount_cents' => 1599]);
    $payment = Payment::factory()->for($account)->create(['payment_request_id' => $request->id]);
    $domain = Domain::factory()->for($account)->create(['name' => 'osiot.com', 'unicode_name' => 'osiot.com']);
    $operation = RegistryOperation::factory()->for($domain)->create();

    Audit::record('order.placed', $this->staff, ['order' => $order->uuid, 'items' => 1], $account->id);
    Audit::record('dns.zone_created', null, ['domain' => 'osiot.com'], $account->id);

    // The number customers are given, wherever staff see an order.
    $number = OrderPlaced::number($order);

    $pages = [
        'order' => [OrderResource::getUrl('view', ['record' => $order]), ['Summary', $number, 'Items', 'Payment', 'Terms accepted', 'start_now', '2026-12-22', 'Fraud screening', 'Audit trail', 'order.placed']],
        'payment' => [PaymentResource::getUrl('view', ['record' => $payment]), ['Summary', 'Paid for', $number, 'Refunds', 'Audit trail']],
        'payment request' => [PaymentRequestResource::getUrl('view', ['record' => $request]), ['Summary', $number, 'Payments received', 'Audit trail']],
        'account' => [AccountResource::getUrl('view', ['record' => $account]), ['Summary', 'Members', 'Domains', 'osiot.com', 'Orders', $number, 'Audit trail', 'order.placed', 'dns.zone_created']],
        'domain' => [DomainResource::getUrl('view', ['record' => $domain]), ['Summary', 'At the registry', 'Registry operations', 'Open differences with the registry', 'Audit trail', 'dns.zone_created']],
        'registry operation' => [RegistryOperationResource::getUrl('view', ['record' => $operation]), []],
    ];

    foreach ($pages as $name => [$url, $sees]) {
        $html = (string) $this->get($url)->assertOk()->getContent();

        expectNorthnameAdminPage($html, $name);

        foreach ($sees as $text) {
            expect($html)->toContain($text);
        }
    }
});

it('greets staff at sign-in in the same theme, with nothing from another host', function () {
    auth()->logout();

    expectNorthnameAdminPage((string) $this->get('/admin/login')->assertOk()->getContent(), 'sign-in');
});

it('draws avatars from initials here instead of asking ui-avatars.com', function () {
    $avatar = (new InitialsAvatarProvider)->get($this->staff);
    $svg = base64_decode(substr($avatar, strlen('data:image/svg+xml;base64,')), true);

    expect($avatar)->toStartWith('data:image/svg+xml;base64,')
        ->and($svg)->toContain('>MM</text>')
        ->and((new InitialsAvatarProvider)->get(User::factory()->make(['name' => '[Robot] ops'])))->toStartWith('data:image/svg+xml;base64,');
});

it('draws buttons solid, with light text, like the storefront, in light and dark mode', function () {
    foreach (['primary' => NorthnameColors::PRIMARY, 'success' => NorthnameColors::SUCCESS, 'danger' => NorthnameColors::DANGER] as $palette) {
        $map = ButtonComponent::make()->getColorMap($palette);

        expect($map['bg'])->toBe(600)
            ->and($map['dark:bg'])->toBe(600)
            ->and($map['text'])->toBeIn([0, 50]);
    }
});

it('shows domains, references and IDs in the mono face everywhere, and nothing else', function () {
    expect(TextColumn::make('domain_name')->getFontFamily())->toBe(FontFamily::Mono)
        ->and(TextColumn::make('gateway_reference')->getFontFamily())->toBe(FontFamily::Mono)
        ->and(TextColumn::make('uuid')->getFontFamily())->toBe(FontFamily::Mono)
        ->and(TextColumn::make('account.name')->getFontFamily())->not->toBe(FontFamily::Mono);
});
