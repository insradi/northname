<?php

namespace App\Filament\Resources\Refunds;

use App\Enums\RefundMethod;
use App\Enums\RefundStatus;
use App\Filament\Resources\Refunds\Actions\ManualPayoutActions;
use App\Filament\Resources\Refunds\Pages\ListRefunds;
use App\Filament\Resources\Refunds\Pages\ViewRefund;
use App\Models\Refund;
use BackedEnum;
use Filament\Actions\ViewAction;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Every refund, and the work list for the ones staff pay out themselves (P36): a bank transfer back, or account
 * credit the customer asked to have paid out. Read-only — a refund is created from a payment or an account, never
 * typed in here, and is changed only by "Mark as sent" or "Cancel".
 */
class RefundResource extends Resource
{
    protected static ?string $model = Refund::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowUturnLeft;

    protected static ?string $recordTitleAttribute = 'uuid';

    public static function getNavigationGroup(): ?string
    {
        return __('Billing');
    }

    /**
     * The badge is the work waiting: refunds nobody has sent yet.
     */
    public static function getNavigationBadge(): ?string
    {
        $waiting = static::waiting()->count();

        return $waiting === 0 ? null : (string) $waiting;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return static::waiting()->exists() ? 'warning' : null;
    }

    /**
     * @return Builder<Refund>
     */
    public static function waiting(): Builder
    {
        return Refund::query()
            ->where('status', RefundStatus::Pending->value)
            ->whereIn('method', [RefundMethod::BankTransfer->value, RefundMethod::CreditWithdrawal->value]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            TextEntry::make('uuid')->label('Refund'),
            TextEntry::make('account.name')->label('Account'),
            TextEntry::make('method')->badge(),
            TextEntry::make('status')->badge(),
            TextEntry::make('amount_cents')->label('Amount')->money('EUR', divideBy: 100),
            TextEntry::make('payment.uuid')->label('Payment')->limit(8)->placeholder('-'),
            TextEntry::make('orderItem.domain_name')->label('Order item')->placeholder('-'),
            TextEntry::make('reason')->columnSpanFull()->placeholder('-'),
            // Only for the refunds staff pay out themselves; it is what to type into the bank.
            TextEntry::make('payout_name')->label('Account holder')->placeholder('-'),
            TextEntry::make('payout_iban')->label('IBAN')->placeholder('-'),
            TextEntry::make('gateway_reference')->label('Reference at the gateway or bank')->placeholder('-'),
            TextEntry::make('createdBy.name')->label('Opened by')->placeholder('-'),
            TextEntry::make('created_at')->dateTime(),
            TextEntry::make('processed_at')->dateTime()->placeholder('-'),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('uuid')->label('Refund')->limit(8)->searchable(),
                TextColumn::make('account.name')->searchable(),
                TextColumn::make('method')->badge(),
                TextColumn::make('status')->badge(),
                TextColumn::make('amount_cents')->label('Amount')->money('EUR', divideBy: 100)->sortable(),
                TextColumn::make('payout_name')->label('Pay to')->placeholder('-')->toggleable(),
                TextColumn::make('created_at')->dateTime()->sortable(),
                TextColumn::make('processed_at')->label('Sent')->dateTime()->placeholder('-')->sortable(),
            ])
            ->defaultSort('created_at', 'desc')
            ->filters([
                SelectFilter::make('status')->options(RefundStatus::class),
                SelectFilter::make('method')->options(RefundMethod::class),
            ])
            ->recordActions([
                ViewAction::make(),
                ManualPayoutActions::markSent(),
                ManualPayoutActions::cancel(),
            ]);
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function canEdit(Model $record): bool
    {
        return false;
    }

    public static function canDelete(Model $record): bool
    {
        return false;
    }

    public static function canDeleteAny(): bool
    {
        return false;
    }

    public static function getPages(): array
    {
        return [
            'index' => ListRefunds::route('/'),
            'view' => ViewRefund::route('/{record}'),
        ];
    }
}
