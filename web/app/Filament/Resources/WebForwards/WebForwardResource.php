<?php

namespace App\Filament\Resources\WebForwards;

use App\Filament\Resources\Domains\DomainResource;
use App\Filament\Resources\WebForwards\Pages\ListWebForwards;
use App\Models\WebForward;
use App\ServiceBox\ServiceBox;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Support\Enums\FontFamily;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * Where customers' names are forwarded (P61), read-only. It answers what a report of abuse asks: which names lead to an
 * address. Suspending the domain (Abuse) stops its forwards.
 */
class WebForwardResource extends Resource
{
    protected static ?string $model = WebForward::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowTopRightOnSquare;

    protected static ?string $slug = 'web-forwards';

    protected static ?string $navigationLabel = 'Web forwarding';

    protected static ?int $navigationSort = 2;

    public static function canAccess(): bool
    {
        return parent::canAccess() && ServiceBox::inUse();
    }

    public static function getNavigationGroup(): ?string
    {
        return 'DNS';
    }

    public static function getModelLabel(): string
    {
        return 'forward';
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('host')
                    ->label('Name')
                    ->fontFamily(FontFamily::Mono)
                    ->searchable()
                    ->sortable()
                    ->url(fn (WebForward $record): string => DomainResource::getUrl('view', ['record' => $record->getAttribute('domain_id')])),
                TextColumn::make('target')->label('Visitors arrive at')->fontFamily(FontFamily::Mono)->searchable()->wrap(),
                TextColumn::make('permanent')
                    ->label('Kind')
                    ->badge()
                    ->color('gray')
                    ->formatStateUsing(fn (bool $state): string => $state ? 'Permanent (301)' : 'Temporary (302)'),
                TextColumn::make('domain.account.name')->label('Account')->searchable(),
                TextColumn::make('domain.status')->label('Domain')->badge(),
                TextColumn::make('updated_at')->label('Set')->dateTime()->sortable(),
            ])
            ->defaultSort('updated_at', 'desc')
            ->filters([
                TernaryFilter::make('permanent')->label('Kind')->trueLabel('Permanent (301)')->falseLabel('Temporary (302)'),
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
            'index' => ListWebForwards::route('/'),
        ];
    }
}
