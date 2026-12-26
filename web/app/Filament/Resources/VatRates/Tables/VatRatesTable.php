<?php

namespace App\Filament\Resources\VatRates\Tables;

use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class VatRatesTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('country_code')->label('Country')->searchable()->sortable(),
                TextColumn::make('type')->label('Rate')->badge(),
                TextColumn::make('rate_bp')
                    ->label('Percentage')
                    ->formatStateUsing(fn (int $state): string => number_format($state / 100, 2).' %')
                    ->sortable(),
                TextColumn::make('valid_from')->date()->sortable(),
                TextColumn::make('valid_to')->date()->placeholder('Current'),
            ])
            ->defaultSort('country_code')
            ->recordActions([
                EditAction::make(),
                DeleteAction::make(),
            ]);
    }
}
