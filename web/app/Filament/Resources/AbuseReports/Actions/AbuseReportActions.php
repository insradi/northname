<?php

namespace App\Filament\Resources\AbuseReports\Actions;

use App\Abuse\AbuseProblem;
use App\Abuse\AbuseReports;
use App\Abuse\DomainSuspensions;
use App\Enums\AbuseCategory;
use App\Enums\AbuseOutcome;
use App\Enums\AbuseReportStatus;
use App\Models\AbuseReport;
use App\Models\Domain;
use App\Models\User;
use BackedEnum;
use Closure;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Checkbox;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;

/**
 * What staff do with an abuse report (P48): take it, notify the holder, suspend the domain and lift it, record where a
 * report of child sexual abuse material was passed on, and close it. App\Abuse enforces the rules and audits; these
 * actions only collect the answers. Staff roles: App\Filament\StaffActions.
 */
class AbuseReportActions
{
    public static function add(): Action
    {
        return Action::make('addAbuseReport')
            ->label('Add a report')
            ->icon(Heroicon::OutlinedPlus)
            ->modalDescription('For a report that came by email, by phone or from a registry. The reporter gets the receipt if you give their email.')
            ->schema([
                Select::make('category')->options(AbuseCategory::class)->required(),
                TextInput::make('domain')->label('Domain or web address')->required()->maxLength(2000),
                Textarea::make('evidence')->label('What was reported')->required()->maxLength(5000)->rows(6),
                TextInput::make('name')->label('Reporter’s name')->maxLength(150),
                TextInput::make('email')->label('Reporter’s email')->email()->maxLength(254),
                TextInput::make('organisation')->label('Organisation')->maxLength(150),
                Toggle::make('authority')->label('From the police or another authority (24 hours to review)'),
                Select::make('locale')
                    ->label('Reporter’s language')
                    ->options(['en' => 'English', 'fi' => 'Finnish', 'sv' => 'Swedish'])
                    ->default('en')
                    ->required(),
            ])
            ->action(function (array $data): void {
                $host = AbuseReports::host(self::text($data, 'domain') ?? '');

                if ($host === null) {
                    Notification::make()->danger()->title('That is not a domain name or a web address.')->send();

                    return;
                }

                $category = $data['category'] ?? null;
                $report = app(AbuseReports::class)->receive([
                    'category' => $category instanceof AbuseCategory ? $category : AbuseCategory::from((string) self::text($data, 'category')),
                    'domain' => $host,
                    'evidence' => (string) self::text($data, 'evidence'),
                    'name' => self::text($data, 'name'),
                    'email' => self::text($data, 'email'),
                    'organisation' => self::text($data, 'organisation'),
                    'authority' => (bool) ($data['authority'] ?? false),
                ], AbuseReport::SOURCE_STAFF, self::text($data, 'locale') ?? 'en', null, self::staff());

                Notification::make()->success()->title('Report '.$report->reference().' added.')->send();
            });
    }

    public static function take(): Action
    {
        return Action::make('takeAbuseReport')
            ->label('Take it')
            ->icon(Heroicon::OutlinedHandRaised)
            ->visible(fn (AbuseReport $record): bool => $record->status === AbuseReportStatus::New)
            ->action(fn (AbuseReport $record) => self::run(function () use ($record): string {
                app(AbuseReports::class)->take($record, self::staff());

                return 'The report is yours.';
            }));
    }

    public static function notifyHolder(): Action
    {
        return Action::make('notifyAbuseHolder')
            ->label('Notify the holder')
            ->icon(Heroicon::OutlinedEnvelope)
            ->requiresConfirmation()
            ->modalDescription(fn (): string => sprintf(
                'The domain’s owners and technical members, and its holder, get a notice in their own language asking them to put it right within %d hours. They are not told who reported it.',
                config()->integer('northname.abuse.holder_reply_hours'),
            ))
            ->visible(fn (AbuseReport $record): bool => $record->domain_id !== null && ! $record->isRestricted()
                && $record->category !== AbuseCategory::DataRequest && $record->status !== AbuseReportStatus::Closed)
            ->action(fn (AbuseReport $record) => self::run(fn (): string => sprintf(
                'Notice sent to %d people.',
                app(AbuseReports::class)->notifyHolder($record, self::staff()),
            )));
    }

    public static function suspend(): Action
    {
        return Action::make('suspendDomain')
            ->label('Suspend the domain')
            ->icon(Heroicon::OutlinedNoSymbol)
            ->color('danger')
            ->requiresConfirmation()
            ->modalDescription(fn (AbuseReport $record): string => self::byHand($record)
                ? 'Northname can’t hold a domain through this registry’s API. Put it on hold in the registry’s own panel (or ask its abuse team) first, then confirm here. The holder is told.'
                : 'Northname puts the domain on hold at the registry: it stops resolving, so its website and email go offline, but it stays registered to its holder. The holder is told.')
            ->schema(fn (AbuseReport $record): array => self::byHand($record)
                ? [Checkbox::make('done_at_registry')->label('I have put it on hold at the registry')->accepted()]
                : [])
            ->visible(fn (AbuseReport $record): bool => $record->domain !== null && ! $record->domain->isSuspended()
                && $record->category !== AbuseCategory::DataRequest)
            ->action(fn (AbuseReport $record, array $data) => self::run(function () use ($record, $data): string {
                $operation = app(DomainSuspensions::class)->suspend($record, self::staff(), (bool) ($data['done_at_registry'] ?? false));

                return $operation === null ? 'The domain is suspended.' : 'The hold is on its way to the registry.';
            }));
    }

    public static function lift(): Action
    {
        return Action::make('liftSuspension')
            ->label('Lift the suspension')
            ->icon(Heroicon::OutlinedArrowUturnLeft)
            ->requiresConfirmation()
            ->modalDescription(fn (AbuseReport $record): string => self::byHand($record)
                ? 'Take the hold off in the registry’s own panel first, then confirm here. The holder is told.'
                : 'Northname takes the hold off at the registry, and the domain comes back online. The holder is told.')
            ->schema(fn (AbuseReport $record): array => self::byHand($record)
                ? [Checkbox::make('done_at_registry')->label('I have taken the hold off at the registry')->accepted()]
                : [])
            ->visible(fn (AbuseReport $record): bool => $record->domain?->isSuspended() === true)
            ->action(fn (AbuseReport $record, array $data) => self::run(function () use ($record, $data): string {
                $domain = $record->domain;

                if (! $domain instanceof Domain) {
                    throw new AbuseProblem('The report names no domain registered through Northname.');
                }

                $operation = app(DomainSuspensions::class)->lift($domain, self::staff(), (bool) ($data['done_at_registry'] ?? false));

                return $operation === null ? 'The suspension is lifted.' : 'The lifting is on its way to the registry.';
            }));
    }

    public static function recordHotline(): Action
    {
        return Action::make('recordHotlineReport')
            ->label('Passed on to the police or hotline')
            ->icon(Heroicon::OutlinedBuildingLibrary)
            ->modalDescription('Report the addresses to the police or a hotline (Nettivihje in Finland) without opening them, then write down the reference they gave.')
            ->schema([
                TextInput::make('reference')->label('Their reference')->required()->maxLength(100),
            ])
            ->visible(fn (AbuseReport $record): bool => $record->isRestricted())
            ->action(fn (AbuseReport $record, array $data) => self::run(function () use ($record, $data): string {
                app(AbuseReports::class)->recordHotline($record, (string) self::text($data, 'reference'), self::staff());

                return 'Reference recorded.';
            }));
    }

    public static function close(): Action
    {
        return Action::make('closeAbuseReport')
            ->label('Close')
            ->icon(Heroicon::OutlinedCheckCircle)
            ->visible(fn (AbuseReport $record): bool => $record->status !== AbuseReportStatus::Closed)
            ->schema(fn (AbuseReport $record): array => array_filter([
                Select::make('outcome')->options(AbuseOutcome::class)->required(),
                Textarea::make('note')->label('Note for staff')->maxLength(2000),
                $record->reporter_email === null ? null : Toggle::make('tell_reporter')->label('Tell the reporter it is closed')->default(true),
            ]))
            ->action(fn (AbuseReport $record, array $data) => self::run(function () use ($record, $data): string {
                $outcome = $data['outcome'] ?? null;

                app(AbuseReports::class)->close(
                    $record,
                    $outcome instanceof AbuseOutcome ? $outcome : AbuseOutcome::from((string) self::text($data, 'outcome')),
                    self::text($data, 'note'),
                    (bool) ($data['tell_reporter'] ?? false),
                    self::staff(),
                );

                return 'The report is closed.';
            }));
    }

    /**
     * Whether staff hold the domain in the registry's own panel, because Northname can't through its API.
     */
    private static function byHand(AbuseReport $record): bool
    {
        return $record->domain !== null && ! app(DomainSuspensions::class)->canHold($record->domain);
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
        } catch (AbuseProblem $problem) {
            Notification::make()->danger()->title($problem->getMessage())->send();

            return;
        }

        Notification::make()->success()->title($done)->send();
    }

    /**
     * @param  array<array-key, mixed>  $data
     */
    private static function text(array $data, string $key): ?string
    {
        $value = $data[$key] ?? null;

        if ($value instanceof BackedEnum) {
            return (string) $value->value;
        }

        $value = is_string($value) ? trim($value) : '';

        return $value === '' ? null : $value;
    }

    private static function staff(): User
    {
        $user = Filament::auth()->user();

        abort_unless($user instanceof User && $user->is_staff, 403);

        return $user;
    }
}
