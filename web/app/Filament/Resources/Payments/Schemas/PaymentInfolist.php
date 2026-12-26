<?php

namespace App\Filament\Resources\Payments\Schemas;

use App\Filament\AuditTrail;
use App\Filament\Resources\Accounts\AccountResource;
use App\Filament\Resources\Orders\OrderResource;
use App\Filament\Resources\PaymentRequests\PaymentRequestResource;
use App\Models\Order;
use App\Models\Payment;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontFamily;

/**
 * A payment in sections (P45): the money, what it paid for, its refunds and its history. The raw gateway payload
 * (encrypted, may contain personal data) is deliberately not shown.
 */
class PaymentInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Summary')
                    ->schema([
                        TextEntry::make('uuid')
                            ->label('Payment')
                            ->copyable(),
                        TextEntry::make('status')
                            ->badge(),
                        TextEntry::make('gateway')
                            ->badge(),
                        TextEntry::make('amount_cents')
                            ->label('Amount')
                            ->money('EUR', divideBy: 100),
                        TextEntry::make('gateway_reference')
                            ->label('Reference')
                            ->placeholder('-')
                            ->copyable(),
                        TextEntry::make('account.name')
                            ->label('Account')
                            ->url(fn (Payment $record): string => AccountResource::getUrl('view', ['record' => $record->account_id])),
                        TextEntry::make('received_at')
                            ->dateTime()
                            ->placeholder('-'),
                        TextEntry::make('gateway_currency')
                            ->placeholder('-'),
                        TextEntry::make('gateway_amount_minor')
                            ->label('Amount in gateway currency (minor units)')
                            ->numeric()
                            ->placeholder('-'),
                    ])
                    ->columns(3)
                    ->columnSpanFull(),
                Section::make('Paid for')
                    ->schema([
                        TextEntry::make('paymentRequest.uuid')
                            ->label('Payment request')
                            ->placeholder('-')
                            ->url(fn (Payment $record): ?string => $record->getAttribute('payment_request_id') === null ? null : PaymentRequestResource::getUrl('view', ['record' => $record->getAttribute('payment_request_id')])),
                        TextEntry::make('paymentRequest.order.uuid')
                            ->label('Order')
                            ->formatStateUsing(fn (string $state): string => Order::numberFrom($state))
                            ->placeholder('-')
                            ->fontFamily(FontFamily::Mono)
                            ->url(function (Payment $record): ?string {
                                $orderId = $record->paymentRequest?->getAttribute('order_id');

                                return $orderId === null ? null : OrderResource::getUrl('view', ['record' => $orderId]);
                            }),
                    ])
                    ->columns(3)
                    ->columnSpanFull(),
                Section::make('Refunds')
                    ->schema([
                        RepeatableEntry::make('refunds')
                            ->hiddenLabel()
                            ->schema([
                                TextEntry::make('method')->badge(),
                                TextEntry::make('status')->badge(),
                                TextEntry::make('amount_cents')->label('Amount')->money('EUR', divideBy: 100),
                                TextEntry::make('reason')->placeholder('-'),
                                TextEntry::make('created_at')->dateTime(),
                            ])
                            ->columns(5)
                            ->placeholder('None.'),
                    ])
                    ->columnSpanFull(),
                AuditTrail::section(fn (Payment $record): array => AuditTrail::naming('payment', (string) $record->uuid, $record->account_id)),
            ]);
    }
}
