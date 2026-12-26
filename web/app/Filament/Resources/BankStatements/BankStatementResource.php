<?php

namespace App\Filament\Resources\BankStatements;

use App\Filament\Resources\BankStatements\Pages\ListBankStatements;
use App\Filament\Resources\BankStatements\Pages\ViewBankStatement;
use App\Models\BankStatement;
use BackedEnum;
use Filament\Actions\ViewAction;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * The camt.053 files imported from the bank (P36). Each one is kept with what it contained, so an arrival can always
 * be traced back to the statement it came from.
 */
class BankStatementResource extends Resource
{
    protected static ?string $model = BankStatement::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedDocumentArrowUp;

    protected static ?string $recordTitleAttribute = 'file_name';

    protected static ?int $navigationSort = 6;

    public static function getNavigationGroup(): ?string
    {
        return __('Billing');
    }

    public static function getNavigationLabel(): string
    {
        return __('Bank statements');
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            TextEntry::make('file_name'),
            TextEntry::make('statement_id')->label('Statement')->placeholder('-'),
            TextEntry::make('account_iban')->label('Account')->placeholder('-'),
            TextEntry::make('from_date')->date()->placeholder('-'),
            TextEntry::make('to_date')->date()->placeholder('-'),
            TextEntry::make('opening_balance_cents')->label('Opening balance')->money('EUR', divideBy: 100)->placeholder('-'),
            TextEntry::make('closing_balance_cents')->label('Closing balance')->money('EUR', divideBy: 100)->placeholder('-'),
            TextEntry::make('entry_count')->label('Lines'),
            TextEntry::make('matched_count')->label('Booked'),
            TextEntry::make('unmatched_count')->label('Not placed')->color(fn (BankStatement $record): string => $record->unmatched_count > 0 ? 'warning' : 'gray'),
            TextEntry::make('importedBy.name')->label('Imported by')->placeholder('-'),
            TextEntry::make('created_at')->dateTime(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('file_name')->searchable(),
                TextColumn::make('account_iban')->label('Account')->placeholder('-'),
                TextColumn::make('from_date')->date()->sortable(),
                TextColumn::make('to_date')->date()->sortable(),
                TextColumn::make('entry_count')->label('Lines'),
                TextColumn::make('matched_count')->label('Booked'),
                TextColumn::make('unmatched_count')
                    ->label('Not placed')
                    ->color(fn (int $state): string => $state > 0 ? 'warning' : 'gray'),
                TextColumn::make('created_at')->label('Imported')->dateTime()->sortable(),
            ])
            ->defaultSort('created_at', 'desc')
            ->recordActions([
                ViewAction::make(),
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
            'index' => ListBankStatements::route('/'),
            'view' => ViewBankStatement::route('/{record}'),
        ];
    }
}
