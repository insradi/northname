<?php

namespace App\Filament\Resources\SupportTickets\Actions;

use App\Enums\StaffAbility;
use App\Enums\SupportTicketStatus;
use App\Helpdesk\ReplyAddress;
use App\Helpdesk\SupportDesk;
use App\Helpdesk\SupportProblem;
use App\Models\CannedReply;
use App\Models\SupportTicket;
use App\Models\User;
use App\Support\Localization\Locales;
use App\Support\StaffAccess;
use Closure;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Support\Icons\Heroicon;

/**
 * What staff do with a support request (P58): answer it (a canned reply fills the answer in the request's language),
 * add a note, take it or give it to someone, enter a message the customer sent another way, close and reopen it.
 * App\Helpdesk\SupportDesk keeps the rules and audits; these only collect the answers. Roles: App\Filament\StaffActions.
 */
class SupportTicketActions
{
    public static function answer(): Action
    {
        return Action::make('replyToTicket')
            ->label('Answer')
            ->icon(Heroicon::OutlinedPaperAirplane)
            ->modalWidth('3xl')
            ->modalDescription(fn (SupportTicket $record): string => sprintf(
                'Emailed to %s in %s, from Northname: staff names are never shown. %s',
                $record->isGuest() ? $record->email.' (with a link to the conversation)' : 'the customer',
                Locales::name($record->locale),
                ReplyAddress::threadsByEmail() ? 'Their emailed reply comes back here.' : 'They answer through the link in the email.',
            ))
            ->schema(fn (SupportTicket $record): array => [
                Select::make('canned')
                    ->label('Canned reply')
                    ->placeholder('None')
                    ->options(fn (): array => CannedReply::query()->where('is_active', true)->orderBy('title')->pluck('title', 'id')->all())
                    ->live()
                    ->afterStateUpdated(function (mixed $state, Set $set) use ($record): void {
                        $reply = is_numeric($state) ? CannedReply::query()->find((int) $state) : null;

                        if ($reply !== null) {
                            $set('body', SupportDesk::cannedText($reply, $record));
                        }
                    }),
                Textarea::make('body')->label('Answer')->required()->rows(12)->maxLength(10000),
                Toggle::make('close')->label('Close the request once it is sent'),
            ])
            ->action(fn (SupportTicket $record, array $data) => self::run(function () use ($record, $data): string {
                app(SupportDesk::class)->answer($record, self::staff(), self::text($data, 'body'));

                if (($data['close'] ?? false) === true) {
                    app(SupportDesk::class)->close($record->refresh(), self::staff());

                    return 'Answer sent, and the request is closed.';
                }

                return 'Answer sent.';
            }));
    }

    public static function note(): Action
    {
        return Action::make('addTicketNote')
            ->label('Note')
            ->icon(Heroicon::OutlinedPencilSquare)
            ->color('gray')
            ->modalDescription('For staff only: never shown to the customer, never emailed.')
            ->schema([
                Textarea::make('body')->label('Note')->required()->rows(6)->maxLength(10000),
            ])
            ->action(fn (SupportTicket $record, array $data) => self::run(function () use ($record, $data): string {
                app(SupportDesk::class)->note($record, self::staff(), self::text($data, 'body'));

                return 'Note added.';
            }));
    }

    public static function take(): Action
    {
        return Action::make('takeTicket')
            ->label('Take it')
            ->icon(Heroicon::OutlinedHandRaised)
            ->color('gray')
            ->visible(fn (SupportTicket $record): bool => $record->status !== SupportTicketStatus::Closed && $record->assigned_to !== Filament::auth()->id())
            ->action(fn (SupportTicket $record) => self::run(function () use ($record): string {
                app(SupportDesk::class)->assign($record, self::staff(), self::staff());

                return 'The request is yours.';
            }));
    }

    public static function assign(): Action
    {
        return Action::make('assignTicket')
            ->label('Give to')
            ->icon(Heroicon::OutlinedUserPlus)
            ->color('gray')
            ->schema([
                Select::make('assignee')
                    ->label('Staff member')
                    ->placeholder('Nobody')
                    ->options(fn (): array => User::query()->where('is_staff', true)->orderBy('name')->get()
                        ->filter(fn (User $user): bool => StaffAccess::allows(StaffAbility::SupportCustomers, $user))
                        ->mapWithKeys(fn (User $user): array => [$user->id => $user->name.' ('.$user->email.')'])
                        ->all()),
            ])
            ->fillForm(fn (SupportTicket $record): array => ['assignee' => $record->assigned_to])
            ->action(fn (SupportTicket $record, array $data) => self::run(function () use ($record, $data): string {
                $assignee = is_numeric($data['assignee'] ?? null) ? User::query()->find((int) $data['assignee']) : null;
                app(SupportDesk::class)->assign($record, $assignee, self::staff());

                return $assignee === null ? 'Nobody has the request now.' : 'Given to '.$assignee->name.'.';
            }));
    }

    public static function addForCustomer(): Action
    {
        return Action::make('addCustomerMessage')
            ->label('Add the customer’s message')
            ->icon(Heroicon::OutlinedInboxArrowDown)
            ->color('gray')
            ->modalDescription('For something the customer sent another way: an email to the reply-to address, or a call. It is added as theirs, and the request waits for our answer again.')
            ->schema([
                Textarea::make('body')->label('What the customer wrote or said')->required()->rows(8)->maxLength(10000),
            ])
            ->action(fn (SupportTicket $record, array $data) => self::run(function () use ($record, $data): string {
                app(SupportDesk::class)->addForCustomer($record, self::staff(), self::text($data, 'body'));

                return 'Added as the customer’s message.';
            }));
    }

    public static function close(): Action
    {
        return Action::make('closeTicket')
            ->label('Close')
            ->icon(Heroicon::OutlinedCheckCircle)
            ->color('gray')
            ->requiresConfirmation()
            ->modalDescription('The customer isn’t emailed. Writing to the request again opens it.')
            ->visible(fn (SupportTicket $record): bool => $record->status !== SupportTicketStatus::Closed)
            ->action(fn (SupportTicket $record) => self::run(function () use ($record): string {
                app(SupportDesk::class)->close($record, self::staff());

                return 'The request is closed.';
            }));
    }

    public static function reopen(): Action
    {
        return Action::make('reopenTicket')
            ->label('Reopen')
            ->icon(Heroicon::OutlinedArrowUturnLeft)
            ->color('gray')
            ->visible(fn (SupportTicket $record): bool => $record->status === SupportTicketStatus::Closed)
            ->action(fn (SupportTicket $record) => self::run(function () use ($record): string {
                app(SupportDesk::class)->reopen($record, self::staff());

                return 'The request is open again.';
            }));
    }

    /**
     * Runs a step and tells staff how it went.
     *
     * @param  Closure(): string  $step
     */
    private static function run(Closure $step): void
    {
        try {
            $done = $step();
        } catch (SupportProblem $problem) {
            Notification::make()->danger()->title($problem->getMessage())->send();

            return;
        }

        Notification::make()->success()->title($done)->send();
    }

    /**
     * @param  array<array-key, mixed>  $data
     */
    private static function text(array $data, string $key): string
    {
        $value = $data[$key] ?? null;

        return is_string($value) ? trim($value) : '';
    }

    private static function staff(): User
    {
        $user = Filament::auth()->user();

        abort_unless($user instanceof User && $user->is_staff, 403);

        return $user;
    }
}
