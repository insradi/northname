<?php

namespace App\Filament\Resources\SupportTickets;

use App\Enums\SupportChannel;
use App\Enums\SupportMessageKind;
use App\Enums\SupportTicketKind;
use App\Enums\SupportTicketStatus;
use App\Filament\AuditTrail;
use App\Filament\Resources\Accounts\AccountResource;
use App\Filament\Resources\Domains\DomainResource;
use App\Filament\Resources\Orders\OrderResource;
use App\Filament\Resources\SupportTickets\Pages\ListSupportTickets;
use App\Filament\Resources\SupportTickets\Pages\ViewSupportTicket;
use App\Models\Order;
use App\Models\SupportMessage;
use App\Models\SupportTicket;
use App\Models\User;
use BackedEnum;
use Filament\Actions\ViewAction;
use Filament\Facades\Filament;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\HtmlString;

/**
 * Admin → Support → Requests (P58): every support request, the conversation with staff's notes, and who it belongs
 * to. Read-only; handled through SupportTicketActions, which App\Helpdesk\SupportDesk audits.
 */
class SupportTicketResource extends Resource
{
    protected static ?string $model = SupportTicket::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedChatBubbleLeftRight;

    protected static ?string $slug = 'support-requests';

    protected static ?string $navigationLabel = 'Requests';

    protected static ?int $navigationSort = 1;

    public static function getNavigationGroup(): ?string
    {
        return 'Support';
    }

    public static function getModelLabel(): string
    {
        return 'support request';
    }

    public static function getNavigationBadge(): ?string
    {
        $waiting = SupportTicket::query()->where('status', SupportTicketStatus::Open->value)->count();

        return $waiting === 0 ? null : (string) $waiting;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        $overdue = SupportTicket::query()
            ->where('status', SupportTicketStatus::Open->value)
            ->where('respond_by', '<=', now())
            ->exists();

        return $overdue ? 'danger' : 'warning';
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            Section::make('Request')
                ->columns(3)
                ->schema([
                    TextEntry::make('reference')->state(fn (SupportTicket $record): string => $record->reference()),
                    TextEntry::make('subject')->columnSpan(2),
                    TextEntry::make('status')->badge(),
                    TextEntry::make('respond_by')
                        ->label('Answer by')
                        ->dateTime()
                        ->placeholder('-')
                        ->color(fn (SupportTicket $record): ?string => $record->isOverdue() ? 'danger' : null),
                    TextEntry::make('assignee.name')->label('Assigned to')->placeholder('Nobody'),
                    TextEntry::make('created_at')->label('Received')->dateTime(),
                    TextEntry::make('channel')
                        ->label('Came')
                        ->state(fn (SupportTicket $record): string => match (true) {
                            ! $record->isGuest() => 'From the client area',
                            $record->channel === SupportChannel::Email => 'By email',
                            default => 'Through the public form',
                        }),
                    TextEntry::make('kind')->badge(),
                    TextEntry::make('locale')->label('Language'),
                    TextEntry::make('closed_at')->label('Closed')->dateTime()->placeholder('-'),
                ]),
            Section::make('Customer')
                ->columns(3)
                ->schema([
                    TextEntry::make('name'),
                    TextEntry::make('email')
                        ->helperText(fn (SupportTicket $record): ?string => $record->isGuest()
                            ? 'Not signed in: nobody has shown this address is theirs. Answers go here, never to an account.'
                            : null),
                    TextEntry::make('account.name')
                        ->label('Account')
                        ->placeholder('- (not signed in)')
                        ->url(fn (SupportTicket $record): ?string => $record->account === null ? null : AccountResource::getUrl('view', ['record' => $record->account])),
                    TextEntry::make('known_customer')
                        ->label('This address in our accounts')
                        ->visible(fn (SupportTicket $record): bool => $record->isGuest())
                        ->state(fn (SupportTicket $record): string => self::knownCustomer($record)),
                    TextEntry::make('ip')->label('Sent from')->placeholder('-'),
                ]),
            Section::make('About')
                ->columns(3)
                ->visible(fn (SupportTicket $record): bool => $record->domain_name !== null || $record->order_id !== null)
                ->schema([
                    TextEntry::make('domain_name')
                        ->label('Domain')
                        ->placeholder('-')
                        ->url(fn (SupportTicket $record): ?string => $record->domain === null ? null : DomainResource::getUrl('view', ['record' => $record->domain])),
                    TextEntry::make('order.uuid')
                        ->label('Order')
                        ->formatStateUsing(fn (string $state): string => Order::numberFrom($state))
                        ->placeholder('-')
                        ->url(fn (SupportTicket $record): ?string => $record->order === null ? null : OrderResource::getUrl('view', ['record' => $record->order])),
                ]),
            Section::make('Conversation')
                ->description('Oldest first. Internal notes are never shown to the customer or emailed.')
                ->schema([
                    RepeatableEntry::make('conversation')
                        ->hiddenLabel()
                        ->state(fn (SupportTicket $record): array => self::conversation($record))
                        ->schema([
                            TextEntry::make('kind')->hiddenLabel()->badge()->color(fn (string $state): string => match ($state) {
                                SupportMessageKind::Staff->getLabel() => 'success',
                                SupportMessageKind::Note->getLabel() => 'warning',
                                default => 'info',
                            }),
                            TextEntry::make('from')->hiddenLabel(),
                            TextEntry::make('when')->hiddenLabel(),
                            TextEntry::make('body')
                                ->hiddenLabel()
                                ->columnSpanFull()
                                ->formatStateUsing(fn (string $state): HtmlString => new HtmlString(nl2br(e($state)))),
                        ])
                        ->columns(3)
                        ->placeholder('No messages.'),
                ])
                ->columnSpanFull(),
            AuditTrail::section(fn (SupportTicket $record): array => AuditTrail::naming('support_ticket', $record->uuid, null)),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('reference')->state(fn (SupportTicket $record): string => $record->reference()),
                TextColumn::make('kind')->badge(),
                TextColumn::make('subject')->limit(60)->searchable()->wrap(),
                TextColumn::make('name')
                    ->label('From')
                    ->description(fn (SupportTicket $record): string => $record->email)
                    ->searchable(['name', 'email']),
                TextColumn::make('status')->badge(),
                TextColumn::make('assignee.name')->label('Assigned to')->placeholder('-'),
                TextColumn::make('respond_by')
                    ->label('Answer by')
                    ->dateTime()
                    ->sortable()
                    ->placeholder('-')
                    ->color(fn (SupportTicket $record): ?string => $record->isOverdue() ? 'danger' : null),
                TextColumn::make('last_message_at')->label('Last message')->since()->sortable(),
            ])
            ->defaultSort('last_message_at', 'desc')
            ->filters([
                SelectFilter::make('status')->options(SupportTicketStatus::class),
                SelectFilter::make('kind')->options(SupportTicketKind::class),
                Filter::make('mine')
                    ->label('Assigned to me')
                    ->query(fn (Builder $query): Builder => $query->where('assigned_to', Filament::auth()->id())),
                Filter::make('unassigned')
                    ->label('Nobody has it')
                    ->query(fn (Builder $query): Builder => $query->whereNull('assigned_to')->where('status', '!=', SupportTicketStatus::Closed->value)),
                Filter::make('overdue')
                    ->label('Past the answer time')
                    ->query(fn (Builder $query): Builder => $query->where('status', SupportTicketStatus::Open->value)->where('respond_by', '<=', now())),
            ])
            ->recordActions([
                ViewAction::make(),
            ]);
    }

    /**
     * The messages as rows for the conversation list: who, when, what.
     *
     * @return array<int, array{kind: string, from: string, when: string, body: string}>
     */
    private static function conversation(SupportTicket $record): array
    {
        return $record->messages()->with('author')->get()->map(fn (SupportMessage $message): array => [
            'kind' => $message->kind->getLabel(),
            'from' => self::author($message, $record),
            'when' => $message->created_at->format('Y-m-d H:i').' · '.$message->channel->getLabel()
                .($message->attachments_dropped > 0 ? ' · '.$message->attachments_dropped.' attachment(s) not kept' : ''),
            'body' => trim($message->body) === '' ? '(no text)' : $message->body,
        ])->all();
    }

    private static function author(SupportMessage $message, SupportTicket $ticket): string
    {
        $author = $message->author;

        return match (true) {
            $message->unverified_sender => 'Email from '.(string) $message->from_email.', not the customer’s address',
            $message->kind === SupportMessageKind::Customer && $message->channel === SupportChannel::Staff => $ticket->name.' (entered by staff)',
            $author !== null => $author->name.($author->is_staff ? '' : ' <'.$author->email.'>'),
            $message->from_email !== null => $ticket->name.' <'.$message->from_email.'>',
            default => $ticket->name,
        };
    }

    /**
     * Whether a customer account uses the address a guest gave: a hint for staff, never a link between the two.
     */
    private static function knownCustomer(SupportTicket $record): string
    {
        $user = User::query()->where('is_staff', false)->where('email', $record->email)->first();

        if ($user === null) {
            return 'No customer uses it.';
        }

        $accounts = $user->accounts()->pluck('name')->implode(', ');

        return 'A customer uses it'.($accounts === '' ? '' : ' (accounts: '.$accounts.')').'. The request stays apart from their accounts.';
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
            'index' => ListSupportTickets::route('/'),
            'view' => ViewSupportTicket::route('/{record}'),
        ];
    }
}
