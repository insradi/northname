<?php

namespace App\Filament\Resources\TldCosts;

use App\Filament\Resources\TldCosts\Pages\CreateTldCost;
use App\Filament\Resources\TldCosts\Pages\EditTldCost;
use App\Filament\Resources\TldCosts\Pages\ListTldCosts;
use App\Filament\Resources\TldCosts\Schemas\TldCostForm;
use App\Filament\Resources\TldCosts\Tables\TldCostsTable;
use App\Models\TldCost;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;

/**
 * Wholesale costs per ending, action and period. Dynadot costs are synced automatically from P21; .fi and .ax are
 * entered here.
 */
class TldCostResource extends Resource
{
    protected static ?string $model = TldCost::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCurrencyEuro;

    protected static ?int $navigationSort = 2;

    public static function getNavigationGroup(): ?string
    {
        return __('Catalogue');
    }

    public static function getNavigationLabel(): string
    {
        return __('Wholesale costs');
    }

    public static function getModelLabel(): string
    {
        return 'wholesale cost';
    }

    public static function getPluralModelLabel(): string
    {
        return 'wholesale costs';
    }

    public static function form(Schema $schema): Schema
    {
        return TldCostForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return TldCostsTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListTldCosts::route('/'),
            'create' => CreateTldCost::route('/create'),
            'edit' => EditTldCost::route('/{record}/edit'),
        ];
    }
}
