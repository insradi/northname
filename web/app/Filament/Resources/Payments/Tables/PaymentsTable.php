<?php

namespace App\Filament\Resources\Payments\Tables;

use Filament\Actions\ViewAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class PaymentsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('uuid')
                    ->label('Payment')
                    ->limit(8)
                    ->searchable(),
                TextColumn::make('account.name')
                    ->searchable(),
                TextColumn::make('gateway')
                    ->badge(),
                TextColumn::make('gateway_reference')
                    ->label('Reference')
                    ->searchable(),
                TextColumn::make('status')
                    ->badge(),
                TextColumn::make('amount_cents')
                    ->label('Amount')
                    ->money('EUR', divideBy: 100)
                    ->sortable(),
                TextColumn::make('received_at')
                    ->dateTime()
                    ->sortable(),
                TextColumn::make('created_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort('created_at', 'desc')
            ->recordActions([
                ViewAction::make(),
            ]);
    }
}
