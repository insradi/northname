<?php

namespace App\Filament\Pages\Settings;

use App\Models\NodeStatus;
use App\Registry\Dynadot\DynadotApi;
use App\Registry\RegistryError;
use App\Settings\Groups\RegistrySettings;
use App\Settings\MissingSettingException;
use BackedEnum;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;

class ManageRegistrySettings extends SettingsPage
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedGlobeEuropeAfrica;

    protected static ?int $navigationSort = 1;

    protected static ?string $slug = 'settings/registries';

    protected static function group(): string
    {
        return RegistrySettings::class;
    }

    /**
     * Asks Dynadot for one price row (a harmless read) and reports what node says about Traficom EPP.
     */
    protected function testConnection(): void
    {
        $lines = [];
        $ok = true;

        try {
            $payload = app(DynadotApi::class)->call('tld_price', ['currency' => 'EUR', 'count_per_page' => '1']);
            $sandbox = app(RegistrySettings::class)->dynadotSandbox();
            $rows = is_array($payload['TldPrice'] ?? null) ? count($payload['TldPrice']) : 0;
            $lines[] = sprintf('Dynadot %s answered (%d price row).', $sandbox ? 'sandbox' : 'production', $rows);
        } catch (MissingSettingException $exception) {
            $ok = false;
            $lines[] = $exception->getMessage();
        } catch (RegistryError $error) {
            $ok = false;
            $lines[] = $error->getMessage();
        }

        $node = NodeStatus::current();

        if ($node === null) {
            $lines[] = 'Traficom EPP: the worker on node has never reported in.';
            $ok = false;
        } else {
            $online = $node->isOnline();
            $ok = $ok && $online && $node->epp_connected;
            $lines[] = sprintf(
                'Traficom EPP: worker %s, EPP %s%s.',
                $online ? 'online' : 'offline',
                $node->epp_connected ? 'connected' : 'not connected',
                $node->environment === null ? '' : ' ('.$node->environment.')',
            );
        }

        $notification = Notification::make()->title(__('Connection test'))->body(implode(' · ', $lines))->persistent();

        ($ok ? $notification->success() : $notification->warning())->send();
    }
}
