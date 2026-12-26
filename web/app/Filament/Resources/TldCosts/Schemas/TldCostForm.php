<?php

namespace App\Filament\Resources\TldCosts\Schemas;

use App\Enums\CostSource;
use App\Enums\PriceAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Schemas\Schema;

class TldCostForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Select::make('tld_id')
                    ->label(__('Ending'))
                    ->relationship('tld', 'name')
                    ->searchable()
                    ->preload()
                    ->required(),
                Select::make('action')
                    ->label(__('Action'))
                    ->options(PriceAction::class)
                    ->required(),
                TextInput::make('years')
                    ->label(__('Period (years)'))
                    ->integer()
                    ->minValue(1)
                    ->maxValue(10)
                    ->default(1)
                    ->required(),
                TextInput::make('cost_cents')
                    ->label(__('Wholesale cost for the whole period'))
                    ->numeric()
                    ->prefix('€')
                    ->step('0.01')
                    ->minValue(0)
                    ->required()
                    ->helperText(__('What the registry or partner charges :brand'))
                    ->formatStateUsing(fn (?int $state): ?string => $state === null ? null : number_format($state / 100, 2, '.', ''))
                    ->dehydrateStateUsing(fn (mixed $state): int => (int) round(((float) $state) * 100)),
                Select::make('source')
                    ->label(__('Source'))
                    ->options(CostSource::class)
                    ->default(CostSource::Manual)
                    ->required(),
                TextInput::make('currency')
                    ->label(__('Currency'))
                    ->default('EUR')
                    ->maxLength(3)
                    ->required(),
            ])
            ->columns(2);
    }
}
