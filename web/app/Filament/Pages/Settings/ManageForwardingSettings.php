<?php

namespace App\Filament\Pages\Settings;

use App\Mail\SmtpProbe;
use App\ServiceBox\ServiceBox;
use App\Settings\Groups\ForwardingSettings;
use BackedEnum;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use RuntimeException;

/**
 * Settings → Email forwarding (P62), where there is a service box. It fetches what it needs within half a minute.
 */
class ManageForwardingSettings extends SettingsPage
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedEnvelopeOpen;

    protected static ?int $navigationSort = 3;

    protected static ?string $slug = 'settings/forwarding';

    protected static function group(): string
    {
        return ForwardingSettings::class;
    }

    public static function canAccess(): bool
    {
        return parent::canAccess() && ServiceBox::inUse();
    }

    /**
     * Tries the mail server entered here, when there is one: connects, starts TLS and signs in. Nothing is sent.
     */
    protected function testConnection(): void
    {
        $settings = app(ForwardingSettings::class);
        $notification = Notification::make()->title('Connection test')->persistent();

        if ($settings->relayHost() === null) {
            $notification->info()->body('Forwarded mail leaves through the connection of Settings → Email: test it there.')->send();

            return;
        }

        try {
            $steps = app(SmtpProbe::class)->check($settings->relayHost(), $settings->relayPort(), $settings->relayEncryption(), $settings->relayUsername(), $settings->relayPassword());
        } catch (RuntimeException $exception) {
            $notification->danger()->body($exception->getMessage())->send();

            return;
        }

        $notification->success()->body(implode(' ', $steps).' Nothing was sent. This was tried from this server, not from the service box.')->send();
    }
}
