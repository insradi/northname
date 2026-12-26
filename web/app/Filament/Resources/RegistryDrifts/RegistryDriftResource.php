<?php

namespace App\Filament\Resources\RegistryDrifts;

use App\Enums\DriftField;
use App\Enums\DriftStatus;
use App\Enums\RegistryBackend;
use App\Filament\Resources\RegistryDrifts\Actions\RegistryDriftActions;
use App\Filament\Resources\RegistryDrifts\Pages\ListRegistryDrifts;
use App\Models\RegistryDrift;
use App\Registry\Reconciliation\DriftText;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * Differences between the registries and Northname's records (P43), found by `registry:reconcile` each night and when
 * Traficom's poll queue names a domain. Staff accept the registry's value or dismiss the difference; nothing here
 * changes anything at a registry.
 */
class RegistryDriftResource extends Resource
{
    protected static ?string $model = RegistryDrift::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowsRightLeft;

    protected static ?string $slug = 'registry-drift';

    public static function getNavigationGroup(): ?string
    {
        return __('Registry');
    }

    public static function getNavigationLabel(): string
    {
        return __('Registry drift');
    }

    public static function getModelLabel(): string
    {
        return __('difference');
    }

    public static function getPluralModelLabel(): string
    {
        return __('Registry drift');
    }

    public static function getNavigationBadge(): ?string
    {
        $open = RegistryDrift::query()->where('status', DriftStatus::Open->value)->count();

        return $open === 0 ? null : (string) $open;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'warning';
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('domain_name')->label('Domain')->searchable()->sortable(),
                TextColumn::make('backend')->label('Registry')->badge(),
                TextColumn::make('field')->label('Difference')->badge(),
                TextColumn::make('ours')->label('Northname')->state(fn (RegistryDrift $record): string => DriftText::ours($record))->wrap(),
                TextColumn::make('theirs')->label('Registry')->state(fn (RegistryDrift $record): string => DriftText::theirs($record))->wrap(),
                TextColumn::make('status')->badge(),
                TextColumn::make('detected_at')->label('Found')->dateTime()->sortable(),
                TextColumn::make('last_seen_at')->label('Last seen')->since()->toggleable(),
                TextColumn::make('note')->placeholder('-')->wrap()->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort('detected_at', 'desc')
            ->filters([
                SelectFilter::make('status')->options(DriftStatus::class)->default(DriftStatus::Open->value),
                SelectFilter::make('backend')->label('Registry')->options(RegistryBackend::class),
                SelectFilter::make('field')->label('Difference')->options(DriftField::class),
            ])
            ->recordActions([
                RegistryDriftActions::accept(),
                RegistryDriftActions::dismiss(),
                RegistryDriftActions::checkAgain(),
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
            'index' => ListRegistryDrifts::route('/'),
        ];
    }
}
