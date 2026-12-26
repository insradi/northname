<?php

namespace App\Filament\Resources\PriceRules\Tables;

use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class PriceRulesTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('tld.name')
                    ->label('Ending')
                    ->formatStateUsing(fn (?string $state): string => $state === null ? 'All endings' : '.'.$state)
                    ->placeholder('All endings')
                    ->sortable(),
                TextColumn::make('action')
                    ->badge()
                    ->placeholder('All actions'),
                TextColumn::make('markup_percent_bp')
                    ->label('Markup')
                    ->formatStateUsing(fn (int $state): string => number_format($state / 100, 2).' %')
                    ->sortable(),
                TextColumn::make('markup_fixed_cents')
                    ->label('Fixed')
                    ->money('EUR', divideBy: 100),
                TextColumn::make('minimum_margin_cents')
                    ->label('Minimum margin')
                    ->money('EUR', divideBy: 100),
                TextColumn::make('rounding')
                    ->badge(),
                TextColumn::make('priority')
                    ->sortable(),
                IconColumn::make('is_active')
                    ->label('Active')
                    ->boolean(),
            ])
            ->defaultSort('priority', 'desc')
            ->recordActions([
                EditAction::make(),
                DeleteAction::make(),
            ]);
    }
}
