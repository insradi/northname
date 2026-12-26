<?php

namespace App\Settings;

use App\Settings\Groups\BackupSettings;
use App\Settings\Groups\BillingSettings;
use App\Settings\Groups\EmailSettings;
use App\Settings\Groups\ForwardingSettings;
use App\Settings\Groups\PaymentSettings;
use App\Settings\Groups\RegistrySettings;

final class SettingsGroups
{
    /**
     * @return list<class-string<SettingsGroup>>
     */
    public static function all(): array
    {
        return [
            RegistrySettings::class,
            PaymentSettings::class,
            EmailSettings::class,
            ForwardingSettings::class,
            BackupSettings::class,
            BillingSettings::class,
        ];
    }
}
