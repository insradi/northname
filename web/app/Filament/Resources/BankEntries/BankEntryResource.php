<?php

namespace App\Filament\Resources\BankEntries;

use App\Enums\BankEntryStatus;
use App\Filament\Resources\BankEntries\Actions\BankEntryActions;
use App\Filament\Resources\BankEntries\Pages\ListBankEntries;
use App\Models\BankStatementEntry;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * Every line of every imported bank statement (P36), and the work list among them: the arrivals whose reference
 * matched nothing. Staff either point a line at the payment request it belongs to, or set it aside.
 */
class BankEntryResource extends Resource
{
    protected static ?string $model = BankStatementEntry::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedQueueList;

    protected static ?int $navigationSort = 7;

    /** Named for what staff call them, not for the table behind them. */
    protected static ?string $slug = 'bank-lines';

    public static function getNavigationGroup(): ?string
    {
        return __('Billing');
    }

    public static function getNavigationLabel(): string
    {
        return __('Bank lines');
    }

    public static function getNavigationBadge(): ?string
    {
        $waiting = BankStatementEntry::query()->where('status', BankEntryStatus::Unmatched->value)->count();

        return $waiting === 0 ? null : (string) $waiting;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'warning';
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('value_date')->label('Date')->date()->sortable(),
                TextColumn::make('payer_name')->label('Payer')->placeholder('-')->searchable(),
                TextColumn::make('reference')->placeholder('-')->searchable(),
                TextColumn::make('amount_cents')->label('Amount')->money('EUR', divideBy: 100)->sortable(),
                TextColumn::make('status')->badge(),
                TextColumn::make('paymentRequest.uuid')->label('Payment request')->limit(8)->placeholder('-'),
                TextColumn::make('statement.file_name')->label('Statement')->limit(20)->toggleable(),
                TextColumn::make('bank_reference')->label('Archive ID')->searchable()->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('note')->placeholder('-')->wrap()->toggleable(),
            ])
            ->defaultSort('value_date', 'desc')
            ->filters([
                SelectFilter::make('status')->options(BankEntryStatus::class)->default(BankEntryStatus::Unmatched->value),
            ])
            ->recordActions([
                BankEntryActions::assign(),
                BankEntryActions::ignore(),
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
            'index' => ListBankEntries::route('/'),
        ];
    }
}
