<?php

namespace App\Filament\Resources\VatRates\Schemas;

use App\Billing\Vat\VatRates;
use App\Support\Localization\Countries;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Schema;

class VatRateForm
{
    public static function configure(Schema $schema): Schema
    {
        $countries = Countries::options('en');

        return $schema->components([
            Select::make('country_code')
                ->label(__('Country'))
                ->options(array_intersect_key($countries, array_flip(VatRates::EU)))
                ->searchable()
                ->required(),
            Select::make('type')
                ->label(__('Rate'))
                ->options(['standard' => __('Standard')])
                ->default('standard')
                ->required()
                ->helperText(__('Only the standard rate applies to domain registration.')),
            TextInput::make('rate_bp')
                ->label(__('Percentage'))
                ->numeric()
                ->suffix('%')
                ->step('0.01')
                ->minValue(0)
                ->maxValue(100)
                ->required()
                ->formatStateUsing(fn (?int $state): string => number_format(((int) $state) / 100, 2, '.', ''))
                ->dehydrateStateUsing(fn (mixed $state): int => (int) round(((float) $state) * 100)),
            DatePicker::make('valid_from')
                ->label(__('Valid from'))
                ->required()
                ->helperText(__('Invoices dated before this keep the older rate.')),
            DatePicker::make('valid_to')
                ->label(__('Valid to'))
                ->helperText(__('Leave empty while the rate is current.')),
        ])->columns(2);
    }
}
