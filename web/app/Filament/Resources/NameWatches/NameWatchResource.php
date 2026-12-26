<?php

namespace App\Filament\Resources\NameWatches;

use App\Enums\WatchEnd;
use App\Enums\WatchStage;
use App\Filament\Resources\NameWatches\Pages\ListNameWatches;
use App\Models\NameWatch;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Support\Enums\FontFamily;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * The names customers have us watch (P65), read-only: what was seen last, when we look again, and why a look learned
 * nothing. What a customer would like to have is nobody else's business, so staff only need it to answer them.
 */
class NameWatchResource extends Resource
{
    protected static ?string $model = NameWatch::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedEye;

    protected static ?string $slug = 'watched-names';

    protected static ?string $navigationLabel = 'Watched names';

    protected static ?int $navigationSort = 9;

    public static function getNavigationGroup(): ?string
    {
        return __('Registry');
    }

    public static function getModelLabel(): string
    {
        return 'watched name';
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('domain')->label('Name')->fontFamily(FontFamily::Mono)->searchable()->sortable(),
                TextColumn::make('stage')->label('Seen')->badge(),
                TextColumn::make('expires_at')->label('Expires')->date()->sortable()->placeholder('Not shown'),
                TextColumn::make('looked_at')->label('Last look')->dateTime()->sortable()->placeholder('Never'),
                TextColumn::make('next_look_at')->label('Next look')->dateTime()->sortable()->placeholder('–'),
                TextColumn::make('problem')->label('Why nothing was learned')->wrap()->placeholder('–'),
                TextColumn::make('account.name')->label('Account')->searchable(),
                TextColumn::make('user.email')->label('Emails go to')->searchable()->placeholder('The account’s first owner'),
                TextColumn::make('ends_at')
                    ->label('Watched until')
                    ->state(fn (NameWatch $record): string => $record->ended_at === null
                        ? (string) $record->ends_at?->toDateString()
                        : $record->ended_at->toDateString().' ('.match ($record->end_reason) {
                            WatchEnd::Free => 'became free',
                            WatchEnd::Yours => 'the account has it',
                            default => 'its year was over',
                        }.')')
                    ->sortable(),
            ])
            ->defaultSort('next_look_at')
            ->filters([
                TernaryFilter::make('ended')
                    ->label('Watched')
                    ->trueLabel('Still watched')
                    ->falseLabel('Ended')
                    ->default(true)
                    ->queries(
                        true: fn (Builder $query): Builder => $query->whereNull('ended_at'),
                        false: fn (Builder $query): Builder => $query->whereNotNull('ended_at'),
                    ),
                SelectFilter::make('stage')->label('Seen')->options(WatchStage::class),
                TernaryFilter::make('problem')->label('Last look')->trueLabel('Learned nothing')->falseLabel('Saw something')->nullable(),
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
            'index' => ListNameWatches::route('/'),
        ];
    }
}
