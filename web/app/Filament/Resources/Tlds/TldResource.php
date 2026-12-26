<?php

namespace App\Filament\Resources\Tlds;

use App\Filament\Resources\Tlds\Pages\CreateTld;
use App\Filament\Resources\Tlds\Pages\EditTld;
use App\Filament\Resources\Tlds\Pages\ListTlds;
use App\Filament\Resources\Tlds\Schemas\TldForm;
use App\Filament\Resources\Tlds\Tables\TldsTable;
use App\Models\Tld;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;

/**
 * The endings Northname sells. Editable: every change is audited by CatalogueObserver.
 */
class TldResource extends Resource
{
    protected static ?string $model = Tld::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedTag;

    protected static ?string $recordTitleAttribute = 'name';

    protected static ?int $navigationSort = 1;

    public static function getNavigationGroup(): ?string
    {
        return __('Catalogue');
    }

    public static function getNavigationLabel(): string
    {
        return __('Endings');
    }

    public static function getModelLabel(): string
    {
        return 'ending';
    }

    public static function getPluralModelLabel(): string
    {
        return 'endings';
    }

    public static function form(Schema $schema): Schema
    {
        return TldForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return TldsTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListTlds::route('/'),
            'create' => CreateTld::route('/create'),
            'edit' => EditTld::route('/{record}/edit'),
        ];
    }
}
