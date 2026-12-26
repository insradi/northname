<?php

namespace App\Filament\Auth;

use Filament\Auth\MultiFactor\App\AppAuthentication;
use Filament\Auth\MultiFactor\App\Contracts\HasAppAuthentication;
use Filament\Facades\Filament;
use LogicException;
use SensitiveParameter;

/**
 * Filament's app authentication with one fix: the QR code on the set-up screen.
 *
 * pragmarx/google2fa-qrcode (Bacon, SVG backend) already returns a complete `data:image/svg+xml;base64,…` URI.
 * Filament assumes raw SVG whenever bacon/bacon-qr-code is installed without imagick and base64-wraps it again,
 * which produces a broken image. Use the library's data URI as-is; only wrap output that is raw SVG.
 */
class NorthnameAppAuthentication extends AppAuthentication
{
    public function generateQrCodeDataUri(#[SensitiveParameter] string $secret): string
    {
        $user = Filament::auth()->user();

        if (! $user instanceof HasAppAuthentication) {
            throw new LogicException('Only a signed-in user can set up app authentication.');
        }

        $qrCode = $this->google2FA->getQRCodeInline(
            $this->getBrandName(),
            $this->getHolderName($user),
            $secret,
        );

        if (str_starts_with($qrCode, 'data:')) {
            return $qrCode;
        }

        return 'data:image/svg+xml;base64,'.base64_encode($qrCode);
    }
}
