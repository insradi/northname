<?php

namespace App\Filament\Resources\PriceRules\Schemas;

use App\Enums\PriceAction;
use App\Enums\RoundingMode;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

class PriceRuleForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema->components([
            Section::make(__('Applies to'))
                ->schema([
                    Select::make('tld_id')
                        ->label(__('Ending'))
                        ->relationship('tld', 'name')
                        ->searchable()
                        ->preload()
                        ->placeholder(__('All endings')),
                    Select::make('action')
                        ->label(__('Action'))
                        ->options(PriceAction::class)
                        ->placeholder(__('All actions')),
                    TextInput::make('priority')
                        ->label(__('Priority'))
                        ->integer()
                        ->default(0)
                        ->required()
                        ->helperText(__('Higher wins between equally specific rules')),
                    Toggle::make('is_active')
                        ->label(__('Active'))
                        ->helperText(__('Endings without an active rule have no price and cannot be ordered')),
                ])
                ->columns(2),
            Section::make(__('Markup'))
                ->schema([
                    TextInput::make('markup_percent_bp')
                        ->label(__('Markup'))
                        ->numeric()
                        ->suffix('%')
                        ->step('0.01')
                        ->minValue(0)
                        ->maxValue(1000)
                        ->default(0)
                        ->required()
                        ->formatStateUsing(fn (?int $state): string => number_format(((int) $state) / 100, 2, '.', ''))
                        ->dehydrateStateUsing(fn (mixed $state): int => (int) round(((float) $state) * 100)),
                    TextInput::make('markup_fixed_cents')
                        ->label(__('Fixed markup'))
                        ->numeric()
                        ->prefix('€')
                        ->step('0.01')
                        ->default(0)
                        ->required()
                        ->formatStateUsing(fn (?int $state): string => number_format(((int) $state) / 100, 2, '.', ''))
                        ->dehydrateStateUsing(fn (mixed $state): int => (int) round(((float) $state) * 100)),
                    TextInput::make('minimum_margin_cents')
                        ->label(__('Minimum margin'))
                        ->numeric()
                        ->prefix('€')
                        ->step('0.01')
                        ->minValue(0)
                        ->default(0)
                        ->required()
                        ->helperText(__('The price is raised if the markup leaves less than this'))
                        ->formatStateUsing(fn (?int $state): string => number_format(((int) $state) / 100, 2, '.', ''))
                        ->dehydrateStateUsing(fn (mixed $state): int => (int) round(((float) $state) * 100)),
                    Select::make('rounding')
                        ->label(__('Rounding'))
                        ->options(RoundingMode::class)
                        ->default(RoundingMode::None)
                        ->required(),
                ])
                ->columns(2),
        ]);
    }
}
