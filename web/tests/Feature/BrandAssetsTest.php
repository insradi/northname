<?php

use App\Models\Order;
use App\Models\User;
use App\Notifications\OrderPlaced;
use App\Support\Brand;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\File;

/*
 * P46: the brand files exist, the pages point at them, and nothing loads from another host.
 */

it('has every generated brand file', function (string $path) {
    expect(File::exists(public_path($path)))->toBeTrue("Missing {$path}; run `npm run brand` on server.");
})->with([
    'favicon.ico',
    'favicon.svg',
    'apple-touch-icon.png',
    'site.webmanifest',
    'brand/mark.svg',
    'brand/mark-dark.svg',
    'brand/mark-black.svg',
    'brand/mark-white.svg',
    'brand/logo-horizontal.svg',
    'brand/logo-horizontal-dark.svg',
    'brand/logo-stacked.svg',
    'brand/logo-horizontal.png',
    'brand/logo-horizontal@2x.png',
    'brand/icon-192.png',
    'brand/icon-512.png',
    'brand/icon-maskable-512.png',
    'brand/og-en.png',
    'brand/og-fi.png',
    'brand/og-sv.png',
    'brand/facebook-cover.png',
    'brand/x-header.png',
    'brand/linkedin-cover.png',
    'brand/profile.png',
    'brand/email-logo.png',
]);

it('keeps the invoice logo where P35 will look for it', function () {
    expect(File::exists(resource_path('brand/invoice-logo.svg')))->toBeTrue()
        ->and(File::exists(resource_path('brand/invoice-logo-mono.svg')))->toBeTrue()
        ->and(File::exists(resource_path('brand/invoice-logo.png')))->toBeTrue();
});

it('needs no font to show the logo, and points at no other host', function (string $path) {
    $svg = File::get(public_path($path));

    // The only URL allowed is the SVG namespace itself, which is an identifier and never fetched.
    $withoutNamespace = str_replace('http://www.w3.org/2000/svg', '', $svg);

    expect($svg)->not->toContain('<text')
        ->and($svg)->not->toContain('font-family')
        ->and($svg)->not->toContain('<image')
        ->and($svg)->not->toContain('xlink:href')
        ->and($withoutNamespace)->not->toContain('http')
        ->and($svg)->toContain('<path');
})->with(['brand/logo-horizontal.svg', 'brand/logo-stacked.svg', 'brand/mark.svg', 'favicon.svg']);

it('has icons at the exact sizes the platforms want', function (string $path, int $width, int $height) {
    [$actualWidth, $actualHeight] = getimagesize(public_path($path));

    expect([$actualWidth, $actualHeight])->toBe([$width, $height]);
})->with([
    ['apple-touch-icon.png', 180, 180],
    ['brand/icon-192.png', 192, 192],
    ['brand/icon-512.png', 512, 512],
    ['brand/icon-maskable-512.png', 512, 512],
    ['brand/og-en.png', 1200, 630],
    ['brand/facebook-cover.png', 851, 315],
    ['brand/x-header.png', 1500, 500],
    ['brand/linkedin-cover.png', 1128, 191],
    ['brand/profile.png', 400, 400],
]);

it('describes itself in the web manifest', function () {
    $manifest = json_decode(File::get(public_path('site.webmanifest')), true);

    // The build draws the files for whoever runs it (P75): on another installation this isn't Northname.
    $madeFor = json_decode(File::get(resource_path('brand/made-for.json')), true);

    expect($manifest['name'])->toBe($madeFor['name'])
        ->and($manifest['theme_color'])->toBe(Brand::THEME_COLOR_LIGHT)
        ->and(collect($manifest['icons'])->pluck('src')->all())
        ->toBe(['/brand/icon-192.png', '/brand/icon-512.png', '/brand/icon-maskable-512.png'])
        ->and(collect($manifest['icons'])->firstWhere('purpose', 'maskable'))->not->toBeNull();
});

it('puts the icons, manifest and link preview on public pages, in each language', function (string $locale) {
    storefrontCatalogue();

    $response = $this->get("/{$locale}");

    $response->assertOk()
        ->assertSee('rel="icon" href="'.asset('favicon.svg').'"', false)
        ->assertSee('rel="manifest" href="'.asset('site.webmanifest').'"', false)
        ->assertSee('rel="apple-touch-icon"', false)
        ->assertSee('property="og:image" content="'.asset("brand/og-{$locale}.png").'"', false)
        ->assertSee('name="twitter:card" content="summary_large_image"', false)
        ->assertSee('content="'.Brand::THEME_COLOR_DARK.'" media="(prefers-color-scheme: dark)"', false);
})->with(['en', 'fi', 'sv']); // The app isn't booted while Pest collects datasets, so the codes are spelled out.

it('shows the storefront header on the sign-in page, without a link preview and not for search engines', function () {
    $this->get('/login')
        ->assertOk()
        ->assertSee('<header class="top">', false)
        ->assertSee('href="'.url('/en').'" aria-label="Northname home"', false)
        ->assertSee('rel="manifest"', false)
        ->assertSee('<meta name="robots" content="noindex">', false)
        ->assertDontSee('og:image', false);
});

it('puts the logo in customer emails', function () {
    $user = User::factory()->create();
    $order = Order::factory()->create(['user_id' => $user->id]);

    $rendered = (string) (new OrderPlaced($order))->toMail($user)->render();

    expect($rendered)->toContain(Brand::emailLogo())
        ->and($rendered)->not->toContain('>Northname</a>');
});

it('brands the admin panel', function () {
    $panel = Filament::getPanel('admin');

    expect($panel->getBrandLogo())->toBe(Brand::logo())
        ->and($panel->getDarkModeBrandLogo())->toBe(Brand::logo(dark: true))
        ->and($panel->getFavicon())->toBe(asset('favicon.ico'));
});
