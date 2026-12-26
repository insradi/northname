<?php

use App\Filament\Auth\NorthnameAppAuthentication;
use App\Models\User;
use Filament\Facades\Filament;

it('renders the authenticator set-up QR code as a single, decodable SVG data URI', function () {
    $this->actingAs(User::factory()->staff()->create());
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    $provider = NorthnameAppAuthentication::make();
    $uri = $provider->generateQrCodeDataUri($provider->generateSecret());

    expect($uri)->toStartWith('data:image/svg+xml;base64,');

    $svg = (string) base64_decode(substr($uri, strlen('data:image/svg+xml;base64,')), true);

    expect($svg)->not->toStartWith('data:')
        ->and($svg)->toContain('<svg');
});

it('uses the fixed provider in the admin panel', function () {
    $providers = Filament::getPanel('admin')->getMultiFactorAuthenticationProviders();

    expect(collect($providers)->contains(fn ($provider) => $provider instanceof NorthnameAppAuthentication))->toBeTrue();
});
