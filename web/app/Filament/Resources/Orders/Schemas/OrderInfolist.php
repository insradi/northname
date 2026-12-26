<?php

namespace App\Filament\Resources\Orders\Schemas;

use App\Filament\AuditTrail;
use App\Filament\Resources\Accounts\AccountResource;
use App\Models\Order;
use App\Models\OrderItem;
use App\Support\Localization\LocaleFormat;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;

/**
 * An order in sections (P45): what it is and what it costs, the names in it, how it is paid, the fraud screening, and
 * what happened to it.
 */
class OrderInfolist
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Summary')
                    ->schema([
                        TextEntry::make('number')
                            ->label('Order')
                            ->state(fn (Order $record): string => Order::numberFrom((string) $record->uuid))
                            ->copyable(),
                        TextEntry::make('status')
                            ->badge(),
                        TextEntry::make('account.name')
                            ->label('Account')
                            ->url(fn (Order $record): string => AccountResource::getUrl('view', ['record' => $record->account_id])),
                        TextEntry::make('user.email')
                            ->label('Placed by')
                            ->placeholder('-'),
                        TextEntry::make('total_cents')
                            ->label('Total')
                            ->money('EUR', divideBy: 100),
                        TextEntry::make('subtotal_cents')
                            ->label('Subtotal')
                            ->money('EUR', divideBy: 100),
                        TextEntry::make('vat_cents')
                            ->label('VAT')
                            ->money('EUR', divideBy: 100),
                        // Already off the total (P71).
                        TextEntry::make('discount_cents')
                            ->label('Taken off by promo codes')
                            ->money('EUR', divideBy: 100)
                            ->visible(fn (Order $record): bool => $record->discount_cents > 0),
                        TextEntry::make('placed_at')
                            ->dateTime()
                            ->placeholder('-'),
                        TextEntry::make('paid_at')
                            ->dateTime()
                            ->placeholder('-'),
                        TextEntry::make('expires_at')
                            ->label('Pay by')
                            ->dateTime()
                            ->placeholder('-'),
                        TextEntry::make('uuid')
                            ->label('ID')
                            ->copyable(),
                    ])
                    ->columns(3)
                    ->columnSpanFull(),
                Section::make('Items')
                    ->schema([
                        RepeatableEntry::make('items')
                            ->hiddenLabel()
                            ->schema([
                                TextEntry::make('type')->badge(),
                                TextEntry::make('domain_name')->label('Domain')->placeholder('-'),
                                TextEntry::make('years')->placeholder('-'),
                                TextEntry::make('amount_cents')->label('Price')->money('EUR', divideBy: 100),
                                TextEntry::make('promo')
                                    ->label('Promo codes')
                                    ->state(fn (OrderItem $record): ?string => $record->discount_cents === 0 ? null : sprintf(
                                        '%s: %s off',
                                        $record->discounts()->orderBy('id')->pluck('code')->implode(', '),
                                        LocaleFormat::money($record->discount_cents, 'EUR', 'en'),
                                    ))
                                    ->placeholder('-'),
                                TextEntry::make('status')->badge(),
                            ])
                            ->columns(6)
                            ->placeholder('No items.'),
                    ])
                    ->columnSpanFull(),
                Section::make('Payment')
                    ->schema([
                        RepeatableEntry::make('paymentRequests')
                            ->hiddenLabel()
                            ->schema([
                                TextEntry::make('gateway')->badge(),
                                TextEntry::make('reference')->placeholder('-'),
                                TextEntry::make('amount_cents')->label('Amount')->money('EUR', divideBy: 100),
                                TextEntry::make('status')->badge(),
                                TextEntry::make('paid_at')->dateTime()->placeholder('-'),
                            ])
                            ->columns(5)
                            ->placeholder('No payment asked for.'),
                    ])
                    ->columnSpanFull(),
                // What the customer accepted (P50). "start_now" ends the right of withdrawal once the order is carried
                // out, so staff look here first when somebody withdraws (docs/runbooks/withdrawals.md).
                Section::make('Terms accepted')
                    ->schema([
                        RepeatableEntry::make('agreements')
                            ->hiddenLabel()
                            ->schema([
                                TextEntry::make('key')->label('Document'),
                                TextEntry::make('version'),
                                TextEntry::make('accepted_at')->label('Accepted')->dateTime(),
                            ])
                            ->columns(3)
                            ->placeholder('Nothing was asked: an automatic renewal, added credit, or an order from before P50.'),
                    ])
                    ->collapsible()
                    ->columnSpanFull(),
                // Fraud screening (P47): the score, and the evidence it was built on. A decision to hold somebody's
                // order has to be explainable months later, so every signal is shown exactly as it was recorded.
                Section::make('Fraud screening')
                    ->schema([
                        TextEntry::make('risk_status')
                            ->label('Screening')
                            ->badge(),
                        TextEntry::make('risk_score')
                            ->label('Risk score'),
                        TextEntry::make('risk_ip')
                            ->label('Placed from')
                            ->placeholder('-'),
                        TextEntry::make('risk_signals')
                            ->label('Why')
                            ->state(fn (Order $record): string => $record->risk_signals === null || $record->risk_signals === []
                                ? 'Nothing stood out.'
                                : implode("\n", array_map(
                                    fn (array $signal): string => sprintf('%s (+%d): %s', $signal['key'], $signal['points'], $signal['detail']),
                                    $record->risk_signals,
                                )))
                            ->columnSpanFull(),
                        TextEntry::make('reviewedBy.email')
                            ->label('Decided by')
                            ->placeholder('-'),
                        TextEntry::make('reviewed_at')
                            ->dateTime()
                            ->placeholder('-'),
                        TextEntry::make('review_note')
                            ->label('Decision note')
                            ->placeholder('-')
                            ->columnSpanFull(),
                    ])
                    ->columns(3)
                    ->collapsible()
                    ->columnSpanFull(),
                AuditTrail::section(fn (Order $record): array => AuditTrail::naming('order', (string) $record->uuid, $record->account_id)),
            ]);
    }
}
