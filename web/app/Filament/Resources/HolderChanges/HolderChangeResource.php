<?php

namespace App\Filament\Resources\HolderChanges;

use App\Enums\HolderChangeStatus;
use App\Enums\RegistryOperationType;
use App\Filament\Resources\HolderChanges\Pages\ListHolderChanges;
use App\Filament\Resources\RegistryOperations\RegistryOperationResource;
use App\Models\Contact;
use App\Models\HolderChange;
use App\Models\RegistryOperation;
use App\Portfolio\HolderChanges;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Resources\Resource;
use Filament\Support\Enums\FontFamily;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Domains on their way to another holder (P66). Traficom's and Dynadot's go through by themselves; those of .ax wait in the
 * .ax tasks and OVH's as a registry operation, where staff report them as done. Everything OVH's order form asks about the
 * new holder is here.
 */
class HolderChangeResource extends Resource
{
    protected static ?string $model = HolderChange::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedIdentification;

    protected static ?string $slug = 'holder-changes';

    protected static ?string $navigationLabel = 'Holder changes';

    protected static ?int $navigationSort = 11;

    public static function getNavigationGroup(): ?string
    {
        return __('Registry');
    }

    public static function getModelLabel(): string
    {
        return 'holder change';
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('created_at')->label('Asked')->dateTime()->sortable(),
                TextColumn::make('domain.unicode_name')->label('Domain')->fontFamily(FontFamily::Mono)->searchable(),
                TextColumn::make('status')->badge(),
                TextColumn::make('present')
                    ->label('Holder now')
                    ->state(fn (HolderChange $record): string => $record->domain === null ? '–' : (HolderChanges::present($record->domain)?->displayName() ?? '–')),
                TextColumn::make('contact')
                    ->label('New holder')
                    ->state(fn (HolderChange $record): array => $record->contact === null ? [] : self::describe($record->contact))
                    ->listWithLineBreaks()
                    ->searchable(query: fn (Builder $query, string $search): Builder => $query->whereHas('contact', fn (Builder $contact): Builder => $contact
                        ->where('last_name', 'like', "%{$search}%")->orWhere('organization', 'like', "%{$search}%")->orWhere('email', 'like', "%{$search}%"))),
                TextColumn::make('problem')
                    ->label('What went wrong')
                    ->state(fn (HolderChange $record): ?string => match ($record->problem) {
                        null => null,
                        HolderChanges::KEY_REFUSED => 'The registry refused the key',
                        HolderChanges::KEY_RAN_OUT => 'Nobody passed on the key in time',
                        default => 'The registry refused the change; the operation says why',
                    })
                    ->wrap()
                    ->placeholder('–'),
                TextColumn::make('key_sent_at')->label('Key sent')->dateTime()->placeholder('–')->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('ended_at')->label('Ended')->dateTime()->sortable()->placeholder('–'),
                TextColumn::make('account.name')->label('Account')->searchable(),
            ])
            ->defaultSort('id', 'desc')
            ->filters([
                SelectFilter::make('status')->options(HolderChangeStatus::class),
            ])
            ->recordActions([
                Action::make('showHolderOperation')
                    ->label('Registry operation')
                    ->icon(Heroicon::OutlinedServerStack)
                    ->url(fn (HolderChange $record): ?string => self::operationUrl($record))
                    ->visible(fn (HolderChange $record): bool => self::operationUrl($record) !== null),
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
            'index' => ListHolderChanges::route('/'),
        ];
    }

    /**
     * What a registry's own panel asks about a holder. Never an identity code: .fi's are sent by the worker.
     *
     * @return list<string>
     */
    private static function describe(Contact $contact): array
    {
        return array_values(array_filter([
            $contact->displayName(),
            $contact->organization === null ? null : trim($contact->first_name.' '.$contact->last_name),
            $contact->registration_number === null ? null : 'Business ID '.$contact->registration_number,
            implode(', ', array_filter([$contact->address_line1, $contact->address_line2, trim($contact->postal_code.' '.$contact->city), $contact->state, $contact->country_code])),
            $contact->email,
            $contact->phone,
        ], fn (?string $line): bool => $line !== null && $line !== ''));
    }

    private static function operationUrl(HolderChange $change): ?string
    {
        $operation = RegistryOperation::query()
            ->where('domain_id', $change->getAttribute('domain_id'))
            ->where('type', RegistryOperationType::ChangeHolder->value)
            ->where('request->change', $change->uuid)
            ->latest('id')
            ->first();

        return $operation === null ? null : RegistryOperationResource::getUrl('view', ['record' => $operation]);
    }
}
