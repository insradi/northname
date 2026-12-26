<?php

namespace App\Filament\Pages\Settings;

use App\Settings\Groups\BillingSettings;
use BackedEnum;
use Filament\Support\Icons\Heroicon;

class ManageBillingSettings extends SettingsPage
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedBuildingOffice;

    protected static ?int $navigationSort = 5;

    protected static ?string $slug = 'settings/billing';

    protected static function group(): string
    {
        return BillingSettings::class;
    }
}
