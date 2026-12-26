<?php

namespace App\Filament\Resources\MailAliases;

use App\Enums\MailPauseReason;
use App\Filament\Resources\Domains\DomainResource;
use App\Filament\Resources\MailAliases\Pages\ListMailAliases;
use App\MailForwarding\EmailForwards;
use App\Models\MailAlias;
use App\Models\MailDestination;
use App\Models\User;
use App\ServiceBox\ServiceBox;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Support\Enums\FontFamily;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * Customers' forwarded addresses (P62): where they go and which are paused. Staff change nothing here but the pause, after
 * a report for instance; suspending the domain (Abuse) stops all of its email.
 */
class MailAliasResource extends Resource
{
    protected static ?string $model = MailAlias::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedEnvelopeOpen;

    protected static ?string $slug = 'mail-aliases';

    protected static ?string $navigationLabel = 'Email forwarding';

    protected static ?int $navigationSort = 3;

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
        return 'forwarded address';
    }

    public static function getPluralModelLabel(): string
    {
        return 'forwarded addresses';
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with(['domain.account', 'destinations']))
            ->columns([
                TextColumn::make('local_part')
                    ->label('Address')
                    ->fontFamily(FontFamily::Mono)
                    ->formatStateUsing(fn (MailAlias $record): string => $record->local_part.'@'.$record->domain?->name)
                    // Also by the whole address.
                    ->searchable(query: fn ($query, string $search) => $query
                        ->where('local_part', 'like', '%'.Str::before($search, '@').'%')
                        ->whereRelation('domain', 'name', 'like', '%'.(str_contains($search, '@') ? Str::after($search, '@') : '').'%'))
                    ->url(fn (MailAlias $record): string => DomainResource::getUrl('view', ['record' => $record->getAttribute('domain_id')])),
                TextColumn::make('domain.name')->label('Domain')->fontFamily(FontFamily::Mono)->searchable()->sortable(),
                TextColumn::make('mailboxes')
                    ->label('Goes to')
                    ->fontFamily(FontFamily::Mono)
                    ->state(fn (MailAlias $record): array => $record->destinations->map(fn (MailDestination $mailbox): string => $mailbox->address.match (true) {
                        $mailbox->stopped_at !== null => ' (said no)',
                        $mailbox->confirmed_at === null => ' (not confirmed)',
                        $mailbox->paused_at !== null => ' (paused: '.($mailbox->pause_reason?->getLabel() ?? '?').')',
                        default => '',
                    })->all())
                    ->listWithLineBreaks()
                    ->searchable(query: fn ($query, string $search) => $query->orWhereHas('destinations', fn ($mailboxes) => $mailboxes->where('address', 'like', "%{$search}%"))),
                TextColumn::make('state')
                    ->label('State')
                    ->badge()
                    ->state(fn (MailAlias $record): string => match (true) {
                        $record->paused_at !== null => 'Paused: '.($record->pause_reason?->getLabel() ?? '?'),
                        ! $record->enabled => 'Off',
                        default => 'On',
                    })
                    ->color(fn (string $state): string => match (true) {
                        $state === 'On' => 'success',
                        $state === 'Off' => 'gray',
                        default => 'danger',
                    }),
                TextColumn::make('domain.account.name')->label('Account')->searchable(),
                TextColumn::make('updated_at')->label('Changed')->dateTime()->sortable(),
            ])
            ->defaultSort('updated_at', 'desc')
            ->filters([
                SelectFilter::make('pause_reason')->label('Paused because of')->options(MailPauseReason::class),
            ])
            ->recordActions([self::pause(), self::letGoOn()]);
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
            'index' => ListMailAliases::route('/'),
        ];
    }

    private static function pause(): Action
    {
        return Action::make('pauseForwarding')
            ->label('Pause')
            ->icon(Heroicon::OutlinedPause)
            ->color('danger')
            ->requiresConfirmation()
            ->modalDescription('Senders are asked to try again later, which their servers do for some days. The customer sees that we paused the address, and can’t switch it on again.')
            ->visible(fn (MailAlias $record): bool => $record->paused_at === null)
            ->action(fn (MailAlias $record) => self::change($record, true, 'Paused.'));
    }

    private static function letGoOn(): Action
    {
        return Action::make('resumeForwarding')
            ->label('Let it go on')
            ->icon(Heroicon::OutlinedPlay)
            ->color('gray')
            ->requiresConfirmation()
            ->visible(fn (MailAlias $record): bool => $record->paused_at !== null)
            ->action(fn (MailAlias $record) => self::change($record, false, 'It goes on within a minute.'));
    }

    private static function change(MailAlias $alias, bool $paused, string $done): void
    {
        $staff = Filament::auth()->user();

        if ($staff instanceof User) {
            app(EmailForwards::class)->pauseByStaff($alias, $staff, $paused);
            Notification::make()->success()->title($done)->send();
        }
    }
}
