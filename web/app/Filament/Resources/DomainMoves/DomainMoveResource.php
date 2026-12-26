<?php

namespace App\Filament\Resources\DomainMoves;

use App\Enums\DomainMoveStatus;
use App\Filament\AuditTrail;
use App\Filament\Resources\DomainMoves\Pages\ListDomainMoves;
use App\Filament\Resources\DomainMoves\Pages\ViewDomainMove;
use App\Models\DomainMove;
use App\Portfolio\DomainMoves;
use BackedEnum;
use Filament\Actions\ViewAction;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Enums\FontFamily;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Domains that customers give to other accounts here (P66), read-only: the two sides settle it between them, and staff look
 * here when one of them asks where a domain went.
 */
class DomainMoveResource extends Resource
{
    protected static ?string $model = DomainMove::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowsRightLeft;

    protected static ?string $slug = 'domain-moves';

    protected static ?string $navigationLabel = 'Moves between accounts';

    protected static ?int $navigationSort = 10;

    public static function getNavigationGroup(): ?string
    {
        return __('Registry');
    }

    public static function getModelLabel(): string
    {
        return 'move between accounts';
    }

    public static function getPluralModelLabel(): string
    {
        return 'moves between accounts';
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('created_at')->label('Started')->dateTime()->sortable(),
                TextColumn::make('names')
                    ->label('Domains')
                    ->state(fn (DomainMove $record): array => DomainMoves::names($record))
                    ->fontFamily(FontFamily::Mono)
                    ->listWithLineBreaks()
                    ->limitList(3)
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query->whereHas('items', fn (Builder $items): Builder => $items->where('domain_name', 'like', '%'.strtolower($search).'%'))),
                TextColumn::make('status')->badge(),
                TextColumn::make('fromAccount.name')->label('From')->searchable(),
                TextColumn::make('to_email')->label('Offered to')->searchable()->placeholder('–'),
                TextColumn::make('toAccount.name')->label('Into')->searchable()->placeholder('–'),
                TextColumn::make('ended_at')->label('Ended')->dateTime()->sortable()->placeholder('–'),
            ])
            ->defaultSort('id', 'desc')
            ->filters([
                SelectFilter::make('status')->options(DomainMoveStatus::class),
            ])
            ->recordActions([
                ViewAction::make(),
            ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Summary')
                ->schema([
                    TextEntry::make('status')->badge(),
                    TextEntry::make('fromAccount.name')->label('From account'),
                    TextEntry::make('startedBy.email')->label('Started by')->placeholder('–'),
                    TextEntry::make('to_email')->label('Offered to')->placeholder('–'),
                    TextEntry::make('toAccount.name')->label('Into account')->placeholder('–'),
                    TextEntry::make('with_mail')->label('Forwarded email')->state(fn (DomainMove $record): string => $record->with_mail ? 'Goes along' : 'Ends with the move'),
                    TextEntry::make('new_holder')->label('Holder')->state(fn (DomainMove $record): string => match ($record->new_holder) {
                        true => 'A new one, named by the receiver',
                        false => 'The same',
                        null => 'Not decided yet',
                    }),
                    TextEntry::make('created_at')->label('Started')->dateTime(),
                    TextEntry::make('offered_at')->label('Offered')->dateTime()->placeholder('–'),
                    TextEntry::make('expires_at')->label('Open until')->dateTime()->placeholder('–'),
                    TextEntry::make('ended_at')->label('Ended')->dateTime()->placeholder('–'),
                    TextEntry::make('agreements')
                        ->label('Terms accepted')
                        ->state(fn (DomainMove $record): array => array_map(fn (string $key, string $version): string => "{$key} ({$version})", array_keys($record->agreements ?? []), array_values($record->agreements ?? [])))
                        ->listWithLineBreaks()
                        ->placeholder('–'),
                    TextEntry::make('names')
                        ->label('Domains')
                        ->state(fn (DomainMove $record): array => DomainMoves::names($record))
                        ->fontFamily(FontFamily::Mono)
                        ->listWithLineBreaks()
                        ->columnSpanFull(),
                ])
                ->columns(3)
                ->columnSpanFull(),
            AuditTrail::section(fn (DomainMove $record): array => AuditTrail::naming('move', $record->uuid, (int) $record->getAttribute('from_account_id'))),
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
            'index' => ListDomainMoves::route('/'),
            'view' => ViewDomainMove::route('/{record}'),
        ];
    }
}
