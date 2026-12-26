<?php

namespace App\Filament\Resources\BackupRuns;

use App\Enums\BackupKind;
use App\Enums\BackupRunStatus;
use App\Filament\Resources\BackupRuns\Pages\ListBackupRuns;
use App\Models\BackupRun;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Number;
use Illuminate\Support\Str;

/**
 * Off-site backups (P04): every backup, storage test and restore check, newest first, as the server reported them.
 * Read-only; the buttons on the list ask the server for a run (App\Backups\Backups::request).
 */
class BackupRunResource extends Resource
{
    protected static ?string $model = BackupRun::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArchiveBox;

    protected static ?string $slug = 'backups';

    protected static ?int $navigationSort = 1;

    public static function getNavigationGroup(): ?string
    {
        return 'System';
    }

    public static function getNavigationLabel(): string
    {
        return 'Backups';
    }

    public static function getModelLabel(): string
    {
        return 'backup run';
    }

    public static function getPluralModelLabel(): string
    {
        return 'Backups';
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('created_at')->label('Asked')->dateTime()->sortable(),
                TextColumn::make('kind')->badge()->color('gray'),
                TextColumn::make('status')->badge(),
                TextColumn::make('trigger')
                    ->label('By')
                    ->state(fn (BackupRun $record): string => $record->trigger === BackupRun::SCHEDULE ? 'Schedule' : ($record->requester->name ?? 'Staff')),
                TextColumn::make('finished_at')->label('Finished')->dateTime()->placeholder('-'),
                TextColumn::make('seconds')->label('Took')->state(fn (BackupRun $record): ?string => $record->seconds === null ? null : self::duration($record->seconds))->placeholder('-'),
                TextColumn::make('bytes')->label('Size')->state(fn (BackupRun $record): ?string => $record->bytes === null ? null : Number::fileSize($record->bytes, maxPrecision: 1))->placeholder('-'),
                TextColumn::make('files')->numeric()->placeholder('-')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('snapshot')->state(fn (BackupRun $record): ?string => $record->snapshot === null ? null : Str::limit($record->snapshot, 8, ''))->placeholder('-')->copyable()->copyableState(fn (BackupRun $record): ?string => $record->snapshot),
                TextColumn::make('details')
                    ->label('What it found')
                    ->state(fn (BackupRun $record): ?string => self::details($record))
                    ->placeholder('-')
                    ->wrap()
                    ->toggleable(),
                TextColumn::make('error')->state(fn (BackupRun $record): ?string => $record->error === null ? null : Str::limit($record->error, 400))->placeholder('-')->color('danger')->wrap(),
            ])
            ->defaultSort('created_at', 'desc')
            ->poll('30s')
            ->filters([
                SelectFilter::make('kind')->options(BackupKind::class),
                SelectFilter::make('status')->options(BackupRunStatus::class),
            ]);
    }

    /**
     * The facts the server reported, as one line ("databases: 3, tables matched: 212").
     */
    public static function details(BackupRun $record): ?string
    {
        $parts = [];

        foreach ($record->details ?? [] as $key => $value) {
            if (is_scalar($value)) {
                $parts[] = str_replace('_', ' ', (string) $key).': '.(is_bool($value) ? ($value ? 'yes' : 'no') : (string) $value);
            }
        }

        return $parts === [] ? null : implode(', ', $parts);
    }

    public static function duration(int $seconds): string
    {
        return $seconds < 120 ? $seconds.' s' : intdiv($seconds, 60).' min '.($seconds % 60).' s';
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
            'index' => ListBackupRuns::route('/'),
        ];
    }
}
