<?php

namespace App\Filament\Resources\MonitorChecks;

use App\Enums\MonitorStatus;
use App\Filament\Resources\MonitorChecks\Pages\ListMonitorChecks;
use App\Models\MonitorCheck;
use App\Monitoring\Monitor;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Monitoring (P04): each check's latest answer, problems first, with when a failure began and when staff were last
 * told. monitor:check fills it every five minutes; nothing here asks anything while the page loads.
 */
class MonitorCheckResource extends Resource
{
    protected static ?string $model = MonitorCheck::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedHeart;

    protected static ?string $slug = 'monitoring';

    protected static ?int $navigationSort = 2;

    public static function getNavigationGroup(): ?string
    {
        return 'System';
    }

    public static function getNavigationLabel(): string
    {
        return 'Monitoring';
    }

    public static function getModelLabel(): string
    {
        return 'check';
    }

    public static function getPluralModelLabel(): string
    {
        return 'Monitoring';
    }

    public static function getNavigationBadge(): ?string
    {
        $failing = MonitorCheck::query()->where('status', MonitorStatus::Failing->value)->count();

        return $failing === 0 ? null : (string) $failing;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'danger';
    }

    public static function table(Table $table): Table
    {
        $labels = [];

        foreach (Monitor::checks() as $check) {
            $labels[$check->key()] = $check->label();
        }

        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->orderByRaw("case status when 'failing' then 0 when 'warning' then 1 when 'unknown' then 2 else 3 end")->orderBy('key'))
            ->columns([
                TextColumn::make('key')->label('Check')->state(fn (MonitorCheck $record): string => $labels[$record->key] ?? $record->key),
                TextColumn::make('status')->badge(),
                TextColumn::make('message')->label('Found')->wrap(),
                TextColumn::make('failing_since')->label('Failing since')->dateTime()->placeholder('-'),
                TextColumn::make('alerted_at')->label('Staff last told')->dateTime()->placeholder('-'),
                TextColumn::make('checked_at')->label('Checked')->since()->placeholder('-'),
            ])
            ->poll('60s')
            ->paginated(false);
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
            'index' => ListMonitorChecks::route('/'),
        ];
    }
}
