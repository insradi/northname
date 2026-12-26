<?php

namespace App\Filament\Resources\Accounts;

use App\Filament\AuditTrail;
use App\Filament\Resources\Accounts\Actions\AccountFreezeActions;
use App\Filament\Resources\Accounts\Pages\ListAccounts;
use App\Filament\Resources\Accounts\Pages\ViewAccount;
use App\Models\Account;
use App\Models\ApiToken;
use App\Models\Domain;
use App\Models\Order;
use App\Models\UndeliverableEmail;
use App\Models\WebhookEndpoint;
use BackedEnum;
use Filament\Actions\ViewAction;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Customer accounts, read-only except for the chargeback freeze (P32). The client area proper is P40.
 */
class AccountResource extends Resource
{
    protected static ?string $model = Account::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedUserGroup;

    protected static ?string $recordTitleAttribute = 'name';

    public static function getNavigationGroup(): ?string
    {
        return __('Billing');
    }

    public static function getNavigationBadge(): ?string
    {
        $frozen = Account::query()->whereNotNull('frozen_at')->count();

        return $frozen === 0 ? null : (string) $frozen;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'danger';
    }

    /**
     * An account in sections (P45): who it is, who is in it, its domains and orders, and its history.
     */
    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Summary')
                ->schema([
                    TextEntry::make('name'),
                    TextEntry::make('credit')
                        ->label('Account credit')
                        ->state(fn (Account $record): int => $record->creditBalanceCents())
                        ->money('EUR', divideBy: 100),
                    TextEntry::make('created_at')
                        ->dateTime(),
                    TextEntry::make('frozen_at')
                        ->label('Frozen since')
                        ->dateTime()
                        ->placeholder('Not frozen')
                        ->color('danger'),
                    TextEntry::make('frozen_reason')
                        ->label('Why')
                        ->placeholder('-'),
                    TextEntry::make('closed_at')
                        ->label('Closed by the customer')
                        ->dateTime()
                        ->placeholder('Open')
                        ->helperText(fn (Account $record): ?string => $record->closed_at === null ? null : ($record->anonymised_at === null
                            ? 'Anonymised by the nightly retention run '.config()->integer('northname.retention.closed_account_days').' days after closing (P57).'
                            : 'Anonymised '.$record->anonymised_at->format('Y-m-d').'.')),
                ])
                ->columns(3)
                ->columnSpanFull(),
            Section::make('Members')
                ->schema([
                    TextEntry::make('users.email')
                        ->label('Members')
                        ->listWithLineBreaks(),
                    // P44: members our email can't reach; Email → Undeliverable addresses has why.
                    TextEntry::make('undeliverable')
                        ->label('Email bounces')
                        ->state(fn (Account $record): array => UndeliverableEmail::openAmong($record->users()->pluck('email')->all()))
                        ->listWithLineBreaks()
                        ->placeholder('None')
                        ->color('danger'),
                ])
                ->columns(2)
                ->columnSpanFull(),
            Section::make('Domains')
                ->description('The ten that expire first.')
                ->schema([
                    RepeatableEntry::make('first_domains')
                        ->hiddenLabel()
                        ->state(fn (Account $record): array => $record->domains()
                            ->orderByRaw('expires_at is null, expires_at')
                            ->limit(10)
                            ->get(['id', 'unicode_name', 'status', 'expires_at'])
                            ->map(fn (Domain $domain): array => [
                                'unicode_name' => $domain->unicode_name,
                                'status' => $domain->status,
                                'expires_at' => $domain->getAttribute('expires_at'),
                            ])
                            ->all())
                        ->schema([
                            TextEntry::make('unicode_name')->label('Domain'),
                            TextEntry::make('status')->badge(),
                            TextEntry::make('expires_at')->dateTime()->placeholder('-'),
                        ])
                        ->columns(3)
                        ->placeholder('None.'),
                ])
                ->collapsible()
                ->columnSpanFull(),
            Section::make('Orders')
                ->description('The latest ten.')
                ->schema([
                    RepeatableEntry::make('latest_orders')
                        ->hiddenLabel()
                        ->state(fn (Account $record): array => $record->orders()
                            ->latest('id')
                            ->limit(10)
                            ->get(['id', 'uuid', 'status', 'total_cents', 'placed_at'])
                            ->map(fn (Order $order): array => [
                                'number' => Order::numberFrom((string) $order->uuid),
                                'status' => $order->status,
                                'total_cents' => $order->total_cents,
                                'placed_at' => $order->getAttribute('placed_at'),
                            ])
                            ->all())
                        ->schema([
                            TextEntry::make('number')->label('Order'),
                            TextEntry::make('status')->badge(),
                            TextEntry::make('total_cents')->label('Total')->money('EUR', divideBy: 100),
                            TextEntry::make('placed_at')->dateTime()->placeholder('-'),
                        ])
                        ->columns(4)
                        ->placeholder('None.'),
                ])
                ->collapsible()
                ->columnSpanFull(),
            // P74: what the customer's own programs may do here, and where we send word of it.
            Section::make('API')
                ->schema([
                    RepeatableEntry::make('api_tokens')
                        ->label('Tokens')
                        ->state(fn (Account $record): array => $record->apiTokens()
                            ->with('user')
                            ->latest('id')
                            ->get()
                            ->map(fn (ApiToken $token): array => [
                                'name' => $token->name,
                                'member' => $token->user?->name,
                                'scopes' => implode(', ', $token->abilities),
                                'last_used_at' => $token->last_used_at,
                                'last_used_ip' => $token->last_used_ip,
                                'expires_at' => $token->expires_at,
                            ])
                            ->all())
                        ->schema([
                            TextEntry::make('name'),
                            TextEntry::make('member')->placeholder('-'),
                            TextEntry::make('scopes'),
                            TextEntry::make('last_used_at')->label('Last used')->dateTime()->placeholder('Never'),
                            TextEntry::make('last_used_ip')->label('From')->placeholder('-'),
                            TextEntry::make('expires_at')->label('Works until')->dateTime()->placeholder('Somebody revokes it'),
                        ])
                        ->columns(3)
                        ->placeholder('None.'),
                    RepeatableEntry::make('webhook_endpoints')
                        ->label('Webhooks')
                        ->state(fn (Account $record): array => $record->webhooks()
                            ->latest('id')
                            ->get()
                            ->map(fn (WebhookEndpoint $webhook): array => [
                                'host' => $webhook->host(),
                                'events' => implode(', ', $webhook->events),
                                'state' => match (true) {
                                    ! $webhook->enabled => 'Off',
                                    $webhook->failing_since !== null => 'Nothing gets through',
                                    default => 'On',
                                },
                                'last_delivered_at' => $webhook->last_delivered_at,
                            ])
                            ->all())
                        ->schema([
                            TextEntry::make('host'),
                            TextEntry::make('events'),
                            TextEntry::make('state')->badge()->color(fn (string $state): string => ['On' => 'success', 'Off' => 'gray'][$state] ?? 'danger'),
                            TextEntry::make('last_delivered_at')->label('Last delivered')->dateTime()->placeholder('Never'),
                        ])
                        ->columns(4)
                        ->placeholder('None.'),
                ])
                ->visible(fn (Account $record): bool => $record->apiTokens()->exists() || $record->webhooks()->exists())
                ->collapsible()
                ->columnSpanFull(),
            AuditTrail::section(fn (Account $record): array => AuditTrail::forAccount($record->id)),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')
                    ->searchable(),
                TextColumn::make('users.email')
                    ->label('Members')
                    ->searchable(),
                TextColumn::make('frozen_at')
                    ->label('Frozen')
                    ->dateTime()
                    ->placeholder('-')
                    ->color('danger')
                    ->sortable(),
                TextColumn::make('created_at')
                    ->dateTime()
                    ->sortable(),
            ])
            ->defaultSort('created_at', 'desc')
            ->filters([
                TernaryFilter::make('frozen')
                    ->label('Frozen')
                    ->queries(
                        true: fn (Builder $query): Builder => $query->whereNotNull('frozen_at'),
                        false: fn (Builder $query): Builder => $query->whereNull('frozen_at'),
                    ),
            ])
            ->recordActions([
                ViewAction::make(),
                AccountFreezeActions::lift(),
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
            'index' => ListAccounts::route('/'),
            'view' => ViewAccount::route('/{record}'),
        ];
    }
}
