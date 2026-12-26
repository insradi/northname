<?php

namespace App\Filament\Resources\VatRates;

use App\Filament\Resources\VatRates\Pages\CreateVatRate;
use App\Filament\Resources\VatRates\Pages\EditVatRate;
use App\Filament\Resources\VatRates\Pages\ListVatRates;
use App\Filament\Resources\VatRates\Schemas\VatRateForm;
use App\Filament\Resources\VatRates\Tables\VatRatesTable;
use App\Models\VatRate;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;

/**
 * The standard VAT rate per country (P35), used for domestic sales and for OSS. Rates change, so each row has a
 * validity period and an old invoice can still be explained years later.
 */
class VatRateResource extends Resource
{
    protected static ?string $model = VatRate::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedReceiptPercent;

    protected static ?int $navigationSort = 4;

    protected static ?string $recordTitleAttribute = 'country_code';

    public static function getNavigationGroup(): ?string
    {
        return __('Billing');
    }

    public static function getNavigationLabel(): string
    {
        return __('VAT rates');
    }

    public static function form(Schema $schema): Schema
    {
        return VatRateForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return VatRatesTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListVatRates::route('/'),
            'create' => CreateVatRate::route('/create'),
            'edit' => EditVatRate::route('/{record}/edit'),
        ];
    }
}
