<?php

namespace App\Filament\Resources\DnsZones;

use App\Enums\DnssecState;
use App\Enums\DnsZoneStatus;
use App\Filament\Resources\DnsZones\Pages\ListDnsZones;
use App\Models\DnsZone;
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
 * Zones on Northname DNS (P41), read-only (P45): whether the provider has every change, the last publishing error,
 * and where DNSSEC stands. Customers change records in the client area; staff see here what is stuck.
 */
class DnsZoneResource extends Resource
{
    protected static ?string $model = DnsZone::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedRectangleStack;

    protected static ?string $slug = 'dns-zones';

    protected static ?string $navigationLabel = 'Zones';

    protected static ?int $navigationSort = 1;

    public static function getNavigationGroup(): ?string
    {
        return 'DNS';
    }

    public static function getModelLabel(): string
    {
        return 'zone';
    }

    public static function getNavigationBadge(): ?string
    {
        $behind = DnsZone::query()->whereColumn('published_version', '<', 'version')->count();

        return $behind === 0 ? null : (string) $behind;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'warning';
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')->label('Zone')->fontFamily(FontFamily::Mono)->searchable()->sortable(),
                TextColumn::make('account.name')->label('Account')->searchable(),
                TextColumn::make('status')->badge(),
                TextColumn::make('published')
                    ->label('Published')
                    ->badge()
                    ->state(fn (DnsZone $record): string => $record->isPublished() ? 'Up to date' : 'Behind by '.($record->version - $record->published_version))
                    ->color(fn (DnsZone $record): string => $record->isPublished() ? 'success' : 'warning'),
                TextColumn::make('publish_error')->label('Last error')->placeholder('-')->wrap()->toggleable(),
                TextColumn::make('dnssec_state')->label('DNSSEC')->badge(),
                TextColumn::make('dnssec_problem')
                    ->label('DNSSEC problem')
                    ->formatStateUsing(fn (string $state): string => match ($state) {
                        DnsZone::PROBLEM_PUBLISH_FAILED => 'The registry did not take the DS record',
                        DnsZone::PROBLEM_REMOVE_FAILED => 'The registry did not remove the DS record',
                        DnsZone::PROBLEM_NOT_DELEGATED => 'Not on Northname DNS, so no DS was sent',
                        default => $state,
                    })
                    ->placeholder('-')
                    ->wrap()
                    ->toggleable(),
                TextColumn::make('provider')->badge()->color('gray')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('published_at')->label('Last published')->dateTime()->placeholder('-')->sortable(),
            ])
            ->defaultSort('name')
            ->filters([
                SelectFilter::make('status')->options(DnsZoneStatus::class),
                SelectFilter::make('dnssec_state')->label('DNSSEC')->options(DnssecState::class),
                TernaryFilter::make('behind')
                    ->label('Published')
                    ->trueLabel('Behind')
                    ->falseLabel('Up to date')
                    ->queries(
                        true: fn (Builder $query): Builder => $query->whereColumn('published_version', '<', 'version'),
                        false: fn (Builder $query): Builder => $query->whereColumn('published_version', '>=', 'version'),
                    ),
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
            'index' => ListDnsZones::route('/'),
        ];
    }
}
