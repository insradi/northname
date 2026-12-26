<?php

namespace App\Filament;

use Filament\AvatarProviders\Contracts\AvatarProvider;
use Filament\Facades\Filament;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;

/**
 * Staff avatars drawn here (P45): initials on the accent colour, as an inline SVG. Filament's default asks
 * ui-avatars.com for them, which would send every staff member's name to another host on every admin page.
 */
final class InitialsAvatarProvider implements AvatarProvider
{
    public function get(Model|Authenticatable $record): string
    {
        $initials = '';

        foreach (preg_split('/\s+/u', trim(Filament::getNameForDefaultAvatar($record))) ?: [] as $word) {
            $letter = preg_replace('/^[^\p{L}\p{N}]+/u', '', $word);

            if (is_string($letter) && $letter !== '' && mb_strlen($initials) < 2) {
                $initials .= mb_strtoupper(mb_substr($letter, 0, 1));
            }
        }

        $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="64" height="64" viewBox="0 0 64 64">'
            .'<rect width="64" height="64" fill="'.NorthnameColors::PRIMARY[600].'"/>'
            .'<text x="32" y="32" dy="0.35em" text-anchor="middle" font-family="Hanken Grotesk, Arial, sans-serif" font-size="26" font-weight="600" fill="#FFFFFF">'
            .htmlspecialchars($initials !== '' ? $initials : '?', ENT_XML1 | ENT_QUOTES, 'UTF-8')
            .'</text></svg>';

        return 'data:image/svg+xml;base64,'.base64_encode($svg);
    }
}
