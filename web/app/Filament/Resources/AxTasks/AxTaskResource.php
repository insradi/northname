<?php

namespace App\Filament\Resources\AxTasks;

use App\Enums\AxTaskStatus;
use App\Filament\Resources\AxTasks\Pages\ListAxTasks;
use App\Filament\Resources\AxTasks\Pages\ViewAxTask;
use App\Filament\Resources\AxTasks\Schemas\AxTaskInfolist;
use App\Filament\Resources\AxTasks\Tables\AxTasksTable;
use App\Models\AxTask;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * The .ax work queue (P23). Tasks are created by the pipeline, never by hand: staff open one, do it at
 * portal.whois.ax, and report the result, which finishes the operation behind it.
 */
class AxTaskResource extends Resource
{
    protected static ?string $model = AxTask::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedClipboardDocumentList;

    protected static ?string $recordTitleAttribute = 'id';

    public static function getNavigationGroup(): ?string
    {
        return __('Registry');
    }

    public static function getModelLabel(): string
    {
        return '.ax task';
    }

    public static function getPluralModelLabel(): string
    {
        return '.ax tasks';
    }

    /**
     * How much manual work is waiting, so nobody has to open the page to find out.
     */
    public static function getNavigationBadge(): ?string
    {
        $open = self::openQuery()->count();

        return $open === 0 ? null : (string) $open;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return self::openQuery()->where('due_at', '<=', now())->exists() ? 'danger' : 'warning';
    }

    public static function infolist(Schema $schema): Schema
    {
        return AxTaskInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return AxTasksTable::configure($table);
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
            'index' => ListAxTasks::route('/'),
            'view' => ViewAxTask::route('/{record}'),
        ];
    }

    /**
     * @return Builder<AxTask>
     */
    private static function openQuery(): Builder
    {
        return AxTask::query()->whereIn('status', [AxTaskStatus::Open->value, AxTaskStatus::InProgress->value]);
    }
}
