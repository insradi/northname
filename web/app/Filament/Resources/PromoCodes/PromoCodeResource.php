<?php

namespace App\Filament\Resources\PromoCodes;

use App\Enums\PriceAction;
use App\Enums\PromoCodeState;
use App\Filament\Resources\PromoCodes\Pages\CreatePromoCode;
use App\Filament\Resources\PromoCodes\Pages\EditPromoCode;
use App\Filament\Resources\PromoCodes\Pages\ListPromoCodes;
use App\Models\PromoCode;
use App\Models\Tld;
use App\Promotions\PromoLoss;
use App\Promotions\PromoLosses;
use App\Promotions\PromoTexts;
use App\Support\Localization\LocaleFormat;
use BackedEnum;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

/**
 * Promo codes (P71): what customers type to pay less. What a code gives can't be changed once somebody has used it, because a
 * domain may keep it for every renewal (App\Models\PromoCode).
 */
class PromoCodeResource extends Resource
{
    protected static ?string $model = PromoCode::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedTicket;

    protected static ?int $navigationSort = 5;

    protected static ?string $recordTitleAttribute = 'code';

    public static function getNavigationGroup(): ?string
    {
        return __('Catalogue');
    }

    public static function getNavigationLabel(): string
    {
        return 'Promo codes';
    }

    public static function form(Schema $schema): Schema
    {
        $promised = fn (?PromoCode $record): bool => $record?->isUsed() === true;

        return $schema->components([
            Section::make('The code')
                ->description(fn (?PromoCode $record): ?string => $promised($record) ? 'Somebody has used it, so what it gives stays as it is. For something else, make a new code and switch this one off.' : null)
                ->schema([
                    TextInput::make('code')
                        ->required()
                        ->minLength(3)
                        ->maxLength(40)
                        ->regex('/^[A-Za-z0-9][A-Za-z0-9-]*$/')
                        ->unique(ignoreRecord: true)
                        ->disabled($promised)
                        ->helperText('Letters, digits and hyphens. Customers may type it in small letters.'),
                    TextInput::make('note')
                        ->maxLength(255)
                        ->helperText('What it is for. Only staff see it.'),
                    Toggle::make('is_active')
                        ->label('Can be used')
                        ->default(true)
                        ->helperText('Switched off, it takes nothing off new orders. Domains that have it for every renewal keep it.'),
                ])
                ->columns(2)
                ->columnSpanFull(),
            Section::make('What it gives')
                ->schema([
                    Radio::make('kind')
                        ->label('Takes off')
                        ->options(['percent' => 'So many per cent', 'amount' => 'An amount'])
                        ->default('percent')
                        ->formatStateUsing(fn (?PromoCode $record): string => $record?->amount_cents === null ? 'percent' : 'amount')
                        ->required()
                        ->live()
                        ->disabled($promised),
                    TextInput::make('percent_bp')
                        ->label('Per cent off')
                        ->numeric()
                        ->suffix('%')
                        ->step('0.01')
                        ->minValue(0.01)
                        ->maxValue(100)
                        ->required()
                        ->visible(fn (Get $get): bool => $get('kind') !== 'amount')
                        ->disabled($promised)
                        ->formatStateUsing(fn (mixed $state): ?string => is_numeric($state) ? number_format(((int) $state) / 100, 2, '.', '') : null)
                        ->dehydrateStateUsing(fn (mixed $state): int => (int) round(((float) $state) * 100)),
                    TextInput::make('amount_cents')
                        ->label('Off each domain')
                        ->numeric()
                        ->prefix('€')
                        ->step('0.01')
                        ->minValue(0.01)
                        ->maxValue(1000)
                        ->required()
                        ->visible(fn (Get $get): bool => $get('kind') === 'amount')
                        ->disabled($promised)
                        ->formatStateUsing(fn (mixed $state): ?string => is_numeric($state) ? number_format(((int) $state) / 100, 2, '.', '') : null)
                        ->dehydrateStateUsing(fn (mixed $state): int => (int) round(((float) $state) * 100)),
                    Radio::make('every_year')
                        ->label('For how long')
                        ->options([0 => 'The first year only', 1 => 'Every year ordered, and every renewal for as long as the domain stays'])
                        ->default(0)
                        ->formatStateUsing(fn (mixed $state): int => (int) $state)
                        ->required()
                        ->disabled($promised)
                        ->helperText('“Every renewal” is a promise: automatic renewals have the discount too, also after the code has ended.'),
                    Toggle::make('combines')
                        ->label('Adds up with other codes that do')
                        ->disabled($promised)
                        ->helperText('Otherwise a domain gets the one that takes off the most.'),
                ])
                ->columns(2)
                ->columnSpanFull(),
            Section::make('What it is for')
                ->schema([
                    CheckboxList::make('actions')
                        ->label('Orders')
                        ->options([PriceAction::Register->value => 'New domains', PriceAction::Transfer->value => 'Domains that move here', PriceAction::Renew->value => 'Renewals'])
                        ->default([PriceAction::Register->value])
                        ->required(),
                    Select::make('endings')
                        ->multiple()
                        ->searchable()
                        ->options(fn (): array => Tld::query()->orderBy('name')->pluck('name', 'name')->map(fn (mixed $name): string => '.'.LocaleFormat::domain((string) $name))->all())
                        ->placeholder('All endings'),
                ])
                ->columns(2)
                ->columnSpanFull(),
            Section::make('When, and how often')
                ->schema([
                    DateTimePicker::make('starts_at')->label('From')->seconds(false)->helperText('UTC. Empty: at once.'),
                    DateTimePicker::make('ends_at')->label('Until')->seconds(false)->after('starts_at')->helperText('UTC. Empty: until you switch it off.'),
                    TextInput::make('most_uses')->label('Domains altogether')->integer()->minValue(1)->placeholder('No limit'),
                    TextInput::make('most_uses_each')->label('Domains for each customer')->integer()->minValue(1)->placeholder('No limit')
                        ->helperText('One keeps somebody from registering a hundred domains with it.'),
                ])
                ->columns(2)
                ->columnSpanFull(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('code')->searchable()->description(fn (PromoCode $record): ?string => $record->note),
                TextColumn::make('gives')->state(fn (PromoCode $record): string => PromoTexts::gives($record))->wrap(),
                TextColumn::make('for')->state(fn (PromoCode $record): string => PromoTexts::covers($record))->wrap(),
                TextColumn::make('state')->state(fn (PromoCode $record): PromoCodeState => $record->state())->badge(),
                TextColumn::make('ends_at')->label('Until')->dateTime()->placeholder('-')->sortable(),
                TextColumn::make('uses')
                    ->label('Domains')
                    ->state(fn (PromoCode $record): string => $record->uses().($record->most_uses === null ? '' : ' of '.$record->most_uses)),
                TextColumn::make('discounts_sum_amount_cents')
                    ->label('Taken off')
                    // In orders that were paid.
                    ->sum(['discounts' => fn ($query) => $query->whereHas('orderItem.order', fn ($order) => $order->whereNotNull('paid_at'))], 'amount_cents')
                    ->money('EUR', divideBy: 100)
                    ->placeholder('-'),
            ])
            ->defaultSort('id', 'desc')
            ->recordActions([
                EditAction::make(),
                DeleteAction::make(),
            ]);
    }

    /**
     * What the form gives, as the table has it. Fields that are locked don't come at all, and stay as they are.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function tidy(array $data): array
    {
        if (is_string($data['code'] ?? null)) {
            $data['code'] = PromoCode::tidy($data['code']);
        }

        if (isset($data['kind'])) {
            $data = [
                ...$data,
                'percent_bp' => $data['kind'] === 'amount' ? null : ($data['percent_bp'] ?? null),
                'amount_cents' => $data['kind'] === 'amount' ? ($data['amount_cents'] ?? null) : null,
            ];
        }

        $data['endings'] = is_array($data['endings'] ?? null) && $data['endings'] !== [] ? array_values($data['endings']) : null;
        unset($data['kind']);

        return $data;
    }

    /**
     * A code may cost money; it shouldn't do so unnoticed.
     */
    public static function warnOfLosses(PromoCode $code): void
    {
        if (! in_array($code->state(), [PromoCodeState::Open, PromoCodeState::NotYet], true)) {
            return;
        }

        $losses = app(PromoLosses::class)->find([$code]);

        if ($losses === []) {
            return;
        }

        $first = implode(', ', array_map(
            fn (PromoLoss $loss): string => sprintf('.%s %s: %s below cost', $loss->ending, $loss->action->value, LocaleFormat::money(-$loss->marginCents(), 'EUR', 'en')),
            array_slice($losses, 0, 5),
        ));

        Notification::make()
            ->warning()
            ->persistent()
            ->title('This code sells below cost')
            ->body($first.(count($losses) > 5 ? ', and '.(count($losses) - 5).' more (Catalogue → Margins)' : ''))
            ->send();
    }

    public static function getPages(): array
    {
        return [
            'index' => ListPromoCodes::route('/'),
            'create' => CreatePromoCode::route('/create'),
            'edit' => EditPromoCode::route('/{record}/edit'),
        ];
    }
}
