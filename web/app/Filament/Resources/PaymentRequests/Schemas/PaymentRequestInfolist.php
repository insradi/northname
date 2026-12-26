<?php

namespace App\Filament\Resources\PaymentRequests\Schemas;

use App\Filament\AuditTrail;
use App\Filament\Resources\Accounts\AccountResource;
use App\Filament\Resources\Orders\OrderResource;
use App\Models\Order;
use App\Models\PaymentRequest;
use App\Payments\RfReference;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontFamily;

/**
 * A payment request in sections (P45): what is asked and by when, the money that came for it, and its history.
 */
class PaymentRequestInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Summary')
                    ->schema([
                        TextEntry::make('reference')
                            ->formatStateUsing(fn (?string $state): string => $state === null ? '-' : RfReference::format($state))
                            ->placeholder('-')
                            ->copyable(),
                        TextEntry::make('status')
                            ->badge(),
                        TextEntry::make('gateway')
                            ->badge(),
                        TextEntry::make('amount_cents')
                            ->label('Amount')
                            ->money('EUR', divideBy: 100),
                        TextEntry::make('account.name')
                            ->label('Account')
                            ->url(fn (PaymentRequest $record): string => AccountResource::getUrl('view', ['record' => $record->account_id])),
                        TextEntry::make('order.uuid')
                            ->label('Order')
                            ->formatStateUsing(fn (string $state): string => Order::numberFrom($state))
                            ->placeholder('-')
                            ->fontFamily(FontFamily::Mono)
                            ->url(fn (PaymentRequest $record): ?string => $record->order_id === null ? null : OrderResource::getUrl('view', ['record' => $record->order_id])),
                        TextEntry::make('expires_at')
                            ->label('Pay by')
                            ->dateTime()
                            ->placeholder('-'),
                        TextEntry::make('paid_at')
                            ->dateTime()
                            ->placeholder('-'),
                        TextEntry::make('created_at')
                            ->dateTime(),
                    ])
                    ->columns(3)
                    ->columnSpanFull(),
                Section::make('Payments received')
                    ->schema([
                        RepeatableEntry::make('payments')
                            ->hiddenLabel()
                            ->schema([
                                TextEntry::make('gateway_reference')
                                    ->label('Reference'),
                                TextEntry::make('amount_cents')
                                    ->label('Amount')
                                    ->money('EUR', divideBy: 100),
                                TextEntry::make('received_at')
                                    ->dateTime(),
                                TextEntry::make('status')
                                    ->badge(),
                            ])
                            ->columns(4)
                            ->placeholder('None yet.'),
                    ])
                    ->columnSpanFull(),
                AuditTrail::section(fn (PaymentRequest $record): array => AuditTrail::naming('payment_request', (string) $record->uuid, $record->account_id)),
            ]);
    }
}
