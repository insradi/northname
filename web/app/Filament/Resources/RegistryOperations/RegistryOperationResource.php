<?php

namespace App\Filament\Resources\RegistryOperations;

use App\Filament\Resources\RegistryOperations\Pages\ListRegistryOperations;
use App\Filament\Resources\RegistryOperations\Pages\ViewRegistryOperation;
use App\Filament\Resources\RegistryOperations\Schemas\RegistryOperationInfolist;
use App\Filament\Resources\RegistryOperations\Tables\RegistryOperationsTable;
use App\Models\RegistryOperation;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * No create, edit or delete: operations are created by the pipeline. Staff can retry or cancel waiting operations
 * (RegistryOperationActions, audited).
 */
class RegistryOperationResource extends Resource
{
    protected static ?string $model = RegistryOperation::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedServerStack;

    protected static ?string $recordTitleAttribute = 'uuid';

    public static function getNavigationGroup(): ?string
    {
        return __('Registry');
    }

    public static function infolist(Schema $schema): Schema
    {
        return RegistryOperationInfolist::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return RegistryOperationsTable::configure($table);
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
            'index' => ListRegistryOperations::route('/'),
            'view' => ViewRegistryOperation::route('/{record}'),
        ];
    }
}
