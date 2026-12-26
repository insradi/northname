<?php

namespace App\Filament\Resources\Drills;

use App\Enums\DrillKind;
use App\Enums\DrillResult;
use App\Filament\Resources\Drills\Pages\ManageDrills;
use App\Models\Drill;
use BackedEnum;
use Filament\Actions\ViewAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

/**
 * Admin → System → Drills (P56): each time the shop was rebuilt from its backup, an alert was tried, or an emergency talked
 * through, and what came of it. ./northname writes down its own rehearsals.
 */
class DrillResource extends Resource
{
    protected static ?string $model = Drill::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedLifebuoy;

    protected static ?string $slug = 'drills';

    protected static ?int $navigationSort = 4;

    public static function getNavigationGroup(): ?string
    {
        return 'System';
    }

    public static function getNavigationLabel(): string
    {
        return 'Drills';
    }

    public static function getModelLabel(): string
    {
        return 'drill';
    }

    public static function getPluralModelLabel(): string
    {
        return 'drills';
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Select::make('kind')->label('What was practised')->options(DrillKind::class)->required(),
            Select::make('result')->label('How it went')->options(DrillResult::class)->required(),
            DatePicker::make('done_on')->label('Day')->default(fn (): string => now()->toDateString())->maxDate(fn (): string => now()->toDateString())->required(),
            TextInput::make('minutes')->label('Minutes it took')->integer()->minValue(1)->maxValue(100000)->helperText('How long customers would have waited.'),
            TextInput::make('summary')->label('In one line')->maxLength(200)->required()->columnSpanFull(),
            Textarea::make('notes')->label('What was learned, and what has to change')->rows(6)->maxLength(5000)->columnSpanFull(),
        ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            TextEntry::make('done_on')->label('Day')->date(),
            TextEntry::make('result')->label('How it went')->badge(),
            TextEntry::make('kind')->label('What was practised'),
            TextEntry::make('minutes')->label('How long it took')->state(fn (Drill $record): ?string => $record->duration())->placeholder('-'),
            TextEntry::make('summary')->label('In one line')->columnSpanFull(),
            TextEntry::make('notes')->label('What was learned, and what has to change')->placeholder('-')->html()
                ->formatStateUsing(fn (string $state): string => nl2br(e($state)))->columnSpanFull(),
            TextEntry::make('recorder.name')->label('Written by')->placeholder('./northname'),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('done_on')->label('Day')->date()->sortable(),
                TextColumn::make('kind')->label('What was practised')->wrap(),
                TextColumn::make('result')->label('How it went')->badge(),
                TextColumn::make('summary')->label('In one line')->wrap()->searchable(),
                TextColumn::make('minutes')->label('Took')->state(fn (Drill $record): ?string => $record->duration())->placeholder('-'),
                TextColumn::make('recorder.name')->label('Written by')->placeholder('./northname'),
            ])
            ->defaultSort(fn ($query) => $query->orderByDesc('done_on')->orderByDesc('id'))
            ->emptyStateHeading('Nothing has been practised yet')
            ->emptyStateDescription('A backup nobody has restored from is a hope. docs/runbooks/drills.md says how to practise, without buying a server.')
            ->recordActions([ViewAction::make()]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageDrills::route('/'),
        ];
    }
}
