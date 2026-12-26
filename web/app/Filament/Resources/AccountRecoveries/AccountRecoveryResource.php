<?php

namespace App\Filament\Resources\AccountRecoveries;

use App\Enums\AccountRecoveryStatus;
use App\Filament\Resources\AccountRecoveries\Pages\ListAccountRecoveries;
use App\Filament\Resources\AccountRecoveries\Pages\ViewAccountRecovery;
use App\Models\AccountRecovery;
use App\Security\AccountRecoveries;
use BackedEnum;
use Filament\Actions\ViewAction;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * Two-factor recoveries (P49): customers who lost their second factor, the identity checks staff did, and the
 * waiting period before it can be removed. Read-only; changed only through the audited actions.
 */
class AccountRecoveryResource extends Resource
{
    protected static ?string $model = AccountRecovery::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedKey;

    protected static ?string $recordTitleAttribute = 'uuid';

    protected static ?string $navigationLabel = '2FA recoveries';

    public static function getNavigationGroup(): ?string
    {
        return 'Security';
    }

    public static function getNavigationBadge(): ?string
    {
        $waiting = AccountRecovery::query()->where('status', AccountRecoveryStatus::Waiting->value)->count();

        return $waiting === 0 ? null : (string) $waiting;
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            TextEntry::make('user.email')->label('Customer'),
            TextEntry::make('status')->badge(),
            TextEntry::make('openedBy.name')->label('Started by')->placeholder('-'),
            TextEntry::make('created_at')->label('Started')->dateTime(),
            TextEntry::make('completes_at')->label('Can be completed from')->dateTime(),
            TextEntry::make('identity_checks')
                ->label('Identity checks done')
                ->formatStateUsing(fn (mixed $state): string => is_string($state) ? (AccountRecoveries::CHECKS[$state] ?? $state) : '-')
                ->listWithLineBreaks(),
            TextEntry::make('notes')->columnSpanFull()->placeholder('-'),
            TextEntry::make('completed_at')->label('Completed')->dateTime()->placeholder('-'),
            TextEntry::make('completedBy.name')->label('Completed by')->placeholder('-'),
            TextEntry::make('cancelled_at')->label('Cancelled')->dateTime()->placeholder('-'),
            TextEntry::make('cancelledBy.email')->label('Cancelled by')->placeholder('-'),
            TextEntry::make('cancel_reason')->label('Why')->placeholder('-'),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('user.email')->label('Customer')->searchable(),
                TextColumn::make('status')->badge(),
                TextColumn::make('openedBy.name')->label('Started by')->placeholder('-'),
                TextColumn::make('completes_at')->label('Can be completed from')->dateTime()->sortable(),
                TextColumn::make('created_at')->label('Started')->dateTime()->sortable(),
            ])
            ->defaultSort('created_at', 'desc')
            ->filters([
                SelectFilter::make('status')->options(AccountRecoveryStatus::class),
            ])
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
            'index' => ListAccountRecoveries::route('/'),
            'view' => ViewAccountRecovery::route('/{record}'),
        ];
    }
}
