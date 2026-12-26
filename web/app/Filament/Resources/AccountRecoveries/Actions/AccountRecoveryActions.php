<?php

namespace App\Filament\Resources\AccountRecoveries\Actions;

use App\Enums\AccountRecoveryStatus;
use App\Models\AccountRecovery;
use App\Models\User;
use App\Security\AccountRecoveries;
use App\Security\SecurityProblem;
use Carbon\CarbonInterface;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Str;

/**
 * Staff steps of a two-factor recovery (P49), as docs/runbooks/account-recovery.md describes them: start one after
 * the identity checks, complete it once the waiting period is over, or cancel it. Every step is audited by
 * App\Security\AccountRecoveries, which also enforces the rules; these actions only collect the answers.
 */
class AccountRecoveryActions
{
    public static function start(): Action
    {
        return Action::make('startRecovery')
            ->label('Start a 2FA recovery')
            ->icon(Heroicon::OutlinedKey)
            ->modalDescription(sprintf(
                'For a customer who lost their authenticator app and recovery codes. Follow the runbook first. Every email on their accounts is told at once, and the recovery can be completed after %d hours.',
                AccountRecoveries::hours(),
            ))
            ->schema([
                TextInput::make('email')->label('Customer’s sign-in email')->email()->required()->maxLength(255),
                CheckboxList::make('checks')
                    ->label('Identity checks you have done')
                    ->options(AccountRecoveries::CHECKS)
                    ->required(),
                Textarea::make('notes')
                    ->label('Notes')
                    ->helperText('How they contacted us and what matched. Never an identity code or a card number.')
                    ->maxLength(2000),
            ])
            ->action(function (array $data): void {
                /** @var array{email?: mixed, checks?: mixed, notes?: mixed} $data */
                $customer = User::query()->where('email', Str::lower(trim(is_string($data['email'] ?? null) ? $data['email'] : '')))->first();

                if ($customer === null) {
                    Notification::make()->danger()->title('Nobody signs in with that email address.')->send();

                    return;
                }

                $checks = array_values(array_filter(is_array($data['checks'] ?? null) ? $data['checks'] : [], is_string(...)));

                try {
                    app(AccountRecoveries::class)->open($customer, self::staff(), $checks, is_string($data['notes'] ?? null) ? $data['notes'] : null);
                } catch (SecurityProblem $problem) {
                    Notification::make()->danger()->title($problem->getMessage())->send();

                    return;
                }

                Notification::make()->success()->title('Recovery started. Everyone on the customer’s accounts has been emailed.')->send();
            });
    }

    public static function complete(): Action
    {
        return Action::make('completeRecovery')
            ->label('Remove two-factor authentication')
            ->icon(Heroicon::OutlinedLockOpen)
            ->color('danger')
            ->requiresConfirmation()
            ->modalDescription('The customer can then sign in with their password alone and set up two-factor authentication again. Their account owners and technical members are alerted.')
            ->visible(fn (AccountRecovery $record): bool => $record->status === AccountRecoveryStatus::Waiting)
            ->disabled(fn (AccountRecovery $record): bool => self::stillWaiting($record))
            ->tooltip(fn (AccountRecovery $record): ?string => self::stillWaiting($record) ? 'The waiting period is not over yet.' : null)
            ->action(function (AccountRecovery $record): void {
                try {
                    app(AccountRecoveries::class)->complete($record, self::staff());
                } catch (SecurityProblem $problem) {
                    Notification::make()->danger()->title($problem->getMessage())->send();

                    return;
                }

                $record->refresh();
                Notification::make()->success()->title('Two-factor authentication removed.')->send();
            });
    }

    public static function cancel(): Action
    {
        return Action::make('cancelRecovery')
            ->label('Cancel')
            ->icon(Heroicon::OutlinedXCircle)
            ->requiresConfirmation()
            ->schema([
                Textarea::make('reason')->label('Why')->required()->maxLength(250),
            ])
            ->visible(fn (AccountRecovery $record): bool => $record->status === AccountRecoveryStatus::Waiting)
            ->action(function (AccountRecovery $record, array $data): void {
                /** @var array{reason?: mixed} $data */
                try {
                    app(AccountRecoveries::class)->cancel($record, self::staff(), is_string($data['reason'] ?? null) ? $data['reason'] : '');
                } catch (SecurityProblem $problem) {
                    Notification::make()->danger()->title($problem->getMessage())->send();

                    return;
                }

                $record->refresh();
                Notification::make()->success()->title('Recovery cancelled. The customer has been told.')->send();
            });
    }

    private static function stillWaiting(AccountRecovery $recovery): bool
    {
        $completesAt = $recovery->getAttribute('completes_at');

        return $completesAt instanceof CarbonInterface && $completesAt->isFuture();
    }

    private static function staff(): User
    {
        $user = Filament::auth()->user();

        abort_unless($user instanceof User && $user->is_staff, 403);

        return $user;
    }
}
