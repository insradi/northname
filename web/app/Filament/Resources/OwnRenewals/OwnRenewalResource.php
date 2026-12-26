<?php

namespace App\Filament\Resources\OwnRenewals;

use App\Enums\OwnRenewalCategory;
use App\Enums\OwnRenewalSource;
use App\Filament\Resources\OwnRenewals\Pages\ManageOwnRenewals;
use App\Models\OwnRenewal;
use App\Models\User;
use App\OwnRenewals\OwnRenewals;
use BackedEnum;
use Carbon\CarbonImmutable;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * "Our renewals" (P55): one list of what Northname itself must renew or pay, soonest first. Rows found automatically
 * (own-renewals:check) are read-only; staff add and keep the rest. Who may change what: OwnRenewalPolicy.
 */
class OwnRenewalResource extends Resource
{
    protected static ?string $model = OwnRenewal::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCalendarDays;

    protected static ?string $slug = 'our-renewals';

    protected static ?string $navigationLabel = 'Our renewals';

    protected static ?int $navigationSort = 1;

    public static function getModelLabel(): string
    {
        return 'renewal';
    }

    public static function getPluralModelLabel(): string
    {
        return 'our renewals';
    }

    public static function getNavigationBadge(): ?string
    {
        $soon = OwnRenewal::query()->whereNotNull('due_on')->where('due_on', '<=', now()->addDays(30)->toDateString())->count();

        return $soon === 0 ? null : (string) $soon;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'warning';
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('title')->required()->maxLength(150),
            Select::make('category')->options(OwnRenewalCategory::class)->required(),
            DatePicker::make('due_on')->label('Due on')->required(),
            Select::make('repeats')->options(['monthly' => 'Every month', 'yearly' => 'Every year'])->placeholder('Once'),
            TextInput::make('amount_cents')
                ->label('Amount (€)')
                ->numeric()
                ->minValue(0)
                ->formatStateUsing(fn (mixed $state): ?string => is_numeric($state) ? number_format(((int) $state) / 100, 2, '.', '') : null)
                ->dehydrateStateUsing(fn (mixed $state): ?int => is_numeric($state) ? (int) round(((float) $state) * 100) : null),
            Textarea::make('notes')->label('How to renew it')->maxLength(2000)->columnSpanFull(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->orderByRaw('due_on is null')->orderBy('due_on'))
            ->columns([
                TextColumn::make('title')->description(fn (OwnRenewal $record): ?string => $record->getAttribute('detail'))->wrap()->searchable(),
                TextColumn::make('due_on')
                    ->label('Due')
                    ->date()
                    ->placeholder('-')
                    ->description(fn (OwnRenewal $record): string => OwnRenewals::when($record->daysLeft(), $record->problem !== null))
                    ->color(fn (OwnRenewal $record): ?string => match (true) {
                        $record->daysLeft() === null => null,
                        $record->daysLeft() <= 7 => 'danger',
                        $record->daysLeft() <= 30 => 'warning',
                        default => null,
                    }),
                TextColumn::make('problem')->label('Last check')->color('danger')->placeholder('-')->wrap(),
                TextColumn::make('category')->badge()->color('gray'),
                TextColumn::make('amount_cents')->label('Amount')->money('EUR', divideBy: 100)->placeholder('-'),
                IconColumn::make('renews_itself')->label('Renews itself')->boolean(),
                TextColumn::make('source')->badge(),
                TextColumn::make('checked_at')->label('Checked')->since()->placeholder('-')->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('source')->options(OwnRenewalSource::class),
                SelectFilter::make('category')->options(OwnRenewalCategory::class),
            ])
            ->recordActions([
                Action::make('markOwnRenewalRenewed')
                    ->label('Renewed')
                    ->icon(Heroicon::OutlinedCheckCircle)
                    ->visible(fn (OwnRenewal $record): bool => $record->source === OwnRenewalSource::Staff)
                    ->schema([
                        DatePicker::make('next_due_on')->label('Next due on')->required(),
                    ])
                    ->fillForm(fn (OwnRenewal $record): array => ['next_due_on' => $record->nextDueOn()?->toDateString()])
                    ->action(function (OwnRenewal $record, array $data): void {
                        $staff = Filament::auth()->user();
                        abort_unless($staff instanceof User, 403);

                        app(OwnRenewals::class)->markRenewed($record, CarbonImmutable::parse((string) ($data['next_due_on'] ?? '')), $staff);
                        Notification::make()->success()->title('Marked as renewed.')->send();
                    }),
                EditAction::make(),
                DeleteAction::make(),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ManageOwnRenewals::route('/'),
        ];
    }
}
