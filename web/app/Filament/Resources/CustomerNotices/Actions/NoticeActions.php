<?php

namespace App\Filament\Resources\CustomerNotices\Actions;

use App\Enums\CustomerNoticeAudience;
use App\Enums\CustomerNoticeStatus;
use App\Filament\Auth\FreshCode;
use App\Filament\Resources\CustomerNotices\CustomerNoticeResource;
use App\Mail\MailRecorder;
use App\Models\CustomerNotice;
use App\Models\User;
use App\Notices\Audience;
use App\Notices\NoticeCopy;
use App\Notices\NoticeProblem;
use App\Notices\NoticeSender;
use App\Notices\UsualTexts;
use App\Support\Localization\Locales;
use Carbon\CarbonImmutable;
use Closure;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\OneTimeCodeInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Notification as Emails;
use Throwable;

/**
 * What owners do with a notice (P56): start from the usual text, send themselves a copy, send it, stop it and go on, put it on
 * the site or take it off. App\Notices\NoticeSender keeps the rules and audits. Roles: App\Filament\StaffActions.
 */
class NoticeActions
{
    /**
     * In the form, beside the kind.
     */
    public static function usualText(): Action
    {
        return Action::make('useUsualText')
            ->label('Fill in the usual text')
            ->icon(Heroicon::OutlinedDocumentText)
            ->visible(fn (Get $get): bool => CustomerNoticeResource::kind($get('kind'))?->hasUsualText() === true)
            ->requiresConfirmation()
            ->modalDescription('It takes the place of the subject and the text in each language.')
            ->action(function (Get $get, Set $set): void {
                $kind = CustomerNoticeResource::kind($get('kind'));

                foreach ($kind === null ? [] : UsualTexts::of($kind) as $locale => $text) {
                    $set("texts.{$locale}.subject", $text['subject']);
                    $set("texts.{$locale}.body", $text['body']);
                }
            });
    }

    public static function send(): Action
    {
        return Action::make('sendNotice')
            ->label('Send…')
            ->icon(Heroicon::OutlinedPaperAirplane)
            ->visible(fn (CustomerNotice $record): bool => $record->isDraft())
            ->disabled(fn (CustomerNotice $record): bool => NoticeSender::problems($record) !== [])
            ->modalHeading('Send this notice?')
            ->modalDescription(fn (CustomerNotice $record): string => self::whatHappens($record))
            ->modalSubmitActionLabel('Send it')
            ->schema(fn (CustomerNotice $record): array => [
                Toggle::make('late')
                    ->label('Send it although it is later than promised')
                    ->helperText(NoticeSender::late($record))
                    ->visible(NoticeSender::late($record) !== null),
                OneTimeCodeInput::make('code')->label('Code from your authenticator app')->required(),
            ])
            ->action(function (CustomerNotice $record, array $data, Action $action): void {
                $staff = self::staff();

                // Before the code, which works only once.
                if (NoticeSender::late($record) !== null && ! (bool) ($data['late'] ?? false)) {
                    Notification::make()->warning()->title('It is later than promised. Nothing was sent.')->body('Say that it goes out all the same, or choose a later day.')->send();
                    $action->halt();
                }

                if (! FreshCode::accepts($data['code'] ?? null, $staff)) {
                    Notification::make()->danger()->title('That code is not valid. Nothing was sent.')->send();
                    $action->halt();
                }

                self::run(function () use ($record, $staff, $data): string {
                    app(NoticeSender::class)->send($record, $staff, (bool) ($data['late'] ?? false));

                    return $record->audience === CustomerNoticeAudience::Site ? 'It stands on the site now.' : 'On its way. You hear here when everybody has it.';
                });
            });
    }

    public static function copyForMe(): Action
    {
        return Action::make('sendNoticeToMe')
            ->label('Send me a copy')
            ->icon(Heroicon::OutlinedEnvelope)
            ->color('gray')
            ->modalDescription(fn (): string => 'To '.self::staff()->email.', as customers would get it.')
            ->schema([
                CheckboxList::make('languages')
                    ->options(array_combine(Locales::codes(), array_map(Locales::englishName(...), Locales::codes())))
                    ->default(Locales::codes())
                    ->required(),
            ])
            ->action(function (CustomerNotice $record, array $data): void {
                try {
                    foreach (array_intersect(Locales::codes(), (array) ($data['languages'] ?? [])) as $locale) {
                        Emails::route('mail', self::staff()->email)->notifyNow((new NoticeCopy($record))->locale($locale));
                    }
                } catch (Throwable $error) {
                    Notification::make()->danger()->title('The copy was not sent')->body(MailRecorder::safeError($error))->persistent()->send();

                    return;
                }

                Notification::make()->success()->title('Sent to you.')->body('Email → Mail log shows what the mail server said.')->send();
            });
    }

    public static function stop(): Action
    {
        return Action::make('stopNotice')
            ->label('Stop')
            ->icon(Heroicon::OutlinedStop)
            ->color('danger')
            ->requiresConfirmation()
            ->modalDescription('No more emails leave. Whoever has one keeps it, so if something in it is wrong, write another notice that says so.')
            ->visible(fn (CustomerNotice $record): bool => $record->canBeStopped())
            ->action(fn (CustomerNotice $record) => self::run(function () use ($record): string {
                app(NoticeSender::class)->stop($record, self::staff());

                return 'Stopped.';
            }));
    }

    public static function goOn(): Action
    {
        return Action::make('continueNotice')
            ->label('Go on sending')
            ->icon(Heroicon::OutlinedPlay)
            ->requiresConfirmation()
            ->modalDescription('It goes to the accounts that don’t have it yet, and to nobody twice.')
            ->visible(fn (CustomerNotice $record): bool => $record->status === CustomerNoticeStatus::Stopped)
            ->action(fn (CustomerNotice $record) => self::run(function () use ($record): string {
                app(NoticeSender::class)->goOn($record, self::staff());

                return 'Going on.';
            }));
    }

    /**
     * For one that has been sent: a draft says it in its form.
     */
    public static function site(): Action
    {
        return Action::make('showNoticeOnSite')
            ->label('On the site')
            ->icon(Heroicon::OutlinedGlobeAlt)
            ->color('gray')
            ->modalDescription('A line on top of every page that leads to the notice.')
            ->visible(fn (CustomerNotice $record): bool => ! $record->isDraft())
            ->schema([
                DateTimePicker::make('until')->label('Until')->seconds(false)->after('now')->helperText('UTC. Empty: it goes off the site now.'),
            ])
            ->fillForm(fn (CustomerNotice $record): array => ['until' => $record->isOnSite() ? $record->shown_until : null])
            ->action(fn (CustomerNotice $record, array $data) => self::run(function () use ($record, $data): string {
                $until = is_string($data['until'] ?? null) && $data['until'] !== '' ? CarbonImmutable::parse($data['until'], 'UTC') : null;
                app(NoticeSender::class)->showUntil($record, $until, self::staff());

                return $until === null ? 'It isn’t on the site any more.' : 'It stands on the site until '.$until->format('Y-m-d H:i').' UTC.';
            }));
    }

    private static function whatHappens(CustomerNotice $record): string
    {
        if ($record->audience === CustomerNoticeAudience::Site) {
            return 'Nobody gets an email. It stands on every page of the site until '.$record->shown_until?->format('Y-m-d H:i').' UTC.';
        }

        $accounts = Audience::waiting($record)->count();
        $minutes = (int) ceil($accounts / max(1, config()->integer('northname.notices.per_minute')));

        return "It goes to {$accounts} account(s) and can’t be taken back. That takes about {$minutes} minute(s), and you can stop it meanwhile."
            .($record->kind->reachesLaterAccounts() && $record->audience->isOpen() ? ' Accounts opened before '.$record->takes_effect_on?->toDateString().' get it too.' : '')
            .($record->shown_until?->isFuture() === true ? ' It also stands on the site until '.$record->shown_until->format('Y-m-d H:i').' UTC.' : '');
    }

    /**
     * @param  Closure(): string  $step
     */
    private static function run(Closure $step): void
    {
        try {
            $done = $step();
        } catch (NoticeProblem $problem) {
            Notification::make()->danger()->title('Not done')->body($problem->getMessage())->persistent()->send();

            return;
        }

        Notification::make()->success()->title($done)->send();
    }

    private static function staff(): User
    {
        $user = Filament::auth()->user();

        abort_unless($user instanceof User && $user->is_staff, 403);

        return $user;
    }
}
