<?php

namespace App\Filament\Resources\TldCosts\Tables;

use App\Enums\PriceAction;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

class TldCostsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('tld.name')
                    ->label('Ending')
                    ->formatStateUsing(fn (string $state): string => '.'.$state)
                    ->searchable()
                    ->sortable(),
                TextColumn::make('action')
                    ->badge(),
                TextColumn::make('years')
                    ->label('Period')
                    ->suffix(' y')
                    ->sortable(),
                TextColumn::make('cost_cents')
                    ->label('Cost')
                    ->money('EUR', divideBy: 100)
                    ->sortable(),
                TextColumn::make('source')
                    ->badge(),
                TextColumn::make('synced_at')
                    ->dateTime()
                    ->placeholder('-')
                    ->sortable(),
                TextColumn::make('updated_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort('tld_id')
            ->filters([
                SelectFilter::make('tld')
                    ->relationship('tld', 'name')
                    ->label('Ending'),
                SelectFilter::make('action')
                    ->options(PriceAction::class),
            ])
            ->recordActions([
                EditAction::make(),
                DeleteAction::make(),
            ]);
    }
}
