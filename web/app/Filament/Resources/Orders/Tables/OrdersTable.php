<?php

namespace App\Filament\Resources\Orders\Tables;

use App\Enums\OrderRiskStatus;
use App\Enums\OrderStatus;
use App\Filament\Resources\Orders\Actions\OrderReviewActions;
use App\Models\Order;
use Filament\Actions\ViewAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

class OrdersTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                // The number the customer sees. The database finds an ID only in small letters, so the search lowers it.
                TextColumn::make('uuid')
                    ->label('Order')
                    ->formatStateUsing(fn (string $state): string => Order::numberFrom($state))
                    ->searchable()
                    ->forceSearchCaseInsensitive(),
                TextColumn::make('account.name')
                    ->searchable(),
                TextColumn::make('user.email')
                    ->label('Placed by')
                    ->searchable(),
                TextColumn::make('status')
                    ->badge(),
                // Fraud screening (P47), in the same colours as every other status (P45).
                TextColumn::make('risk_status')
                    ->label('Screening')
                    ->badge(),
                TextColumn::make('risk_score')
                    ->label('Score')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('total_cents')
                    ->label('Total')
                    ->money('EUR', divideBy: 100)
                    ->sortable(),
                TextColumn::make('placed_at')
                    ->dateTime()
                    ->sortable(),
                TextColumn::make('paid_at')
                    ->dateTime()
                    ->sortable(),
                TextColumn::make('created_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort('created_at', 'desc')
            ->filters([
                SelectFilter::make('status')->options(OrderStatus::class),
                SelectFilter::make('risk_status')->label('Screening')->options(OrderRiskStatus::class),
            ])
            ->recordActions([
                ViewAction::make(),
                OrderReviewActions::approve(),
                OrderReviewActions::reject(),
            ]);
    }
}
