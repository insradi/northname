<?php

namespace App\Filament\Resources\PaymentRequests\Tables;

use App\Enums\PaymentGateway;
use App\Enums\PaymentRequestStatus;
use App\Filament\Resources\PaymentRequests\Actions\RecordBankPayment;
use App\Models\Order;
use App\Payments\RfReference;
use Filament\Actions\ViewAction;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class PaymentRequestsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('reference')
                    ->formatStateUsing(fn (?string $state): string => $state === null ? '-' : RfReference::format($state))
                    // Bank statements print references in groups; match them with or without the spaces.
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query->where('reference', 'like', '%'.RfReference::normalize($search).'%'))
                    ->copyable(),
                TextColumn::make('account.name')
                    ->searchable(),
                TextColumn::make('order.uuid')
                    ->label('Order')
                    ->formatStateUsing(fn (string $state): string => Order::numberFrom($state))
                    ->searchable()
                    ->forceSearchCaseInsensitive(),
                TextColumn::make('gateway')
                    ->badge(),
                TextColumn::make('status')
                    ->badge(),
                TextColumn::make('amount_cents')
                    ->label('Amount')
                    ->money('EUR', divideBy: 100)
                    ->sortable(),
                TextColumn::make('payments_sum_amount_cents')
                    ->label('Received')
                    ->sum('payments', 'amount_cents')
                    ->money('EUR', divideBy: 100)
                    ->placeholder('-'),
                TextColumn::make('expires_at')
                    ->label('Pay by')
                    ->dateTime()
                    ->sortable(),
                TextColumn::make('paid_at')
                    ->dateTime()
                    ->sortable()
                    ->placeholder('-'),
                TextColumn::make('created_at')
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort('created_at', 'desc')
            ->filters([
                SelectFilter::make('status')
                    ->options(PaymentRequestStatus::class),
                SelectFilter::make('gateway')
                    ->options(PaymentGateway::class),
            ])
            ->recordActions([
                ViewAction::make(),
                RecordBankPayment::make(),
            ]);
    }
}
