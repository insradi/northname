<?php

namespace App\Filament\Resources\Invitations\Actions;

use App\Enums\InvitationStatus;
use App\Invitations\InvitationRewards;
use App\Models\Invitation;
use App\Models\User;
use App\Support\Localization\LocaleFormat;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;

/**
 * What staff decide about an invitation (P71): give the credit after all, or don't.
 */
class InvitationActions
{
    public static function give(): Action
    {
        return Action::make('giveInvitationCredit')
            ->label('Give the credit')
            ->icon(Heroicon::OutlinedCheck)
            ->color('success')
            ->visible(fn (Invitation $record): bool => in_array($record->status, [InvitationStatus::Review, InvitationStatus::Refused], true))
            ->requiresConfirmation()
            ->modalDescription(fn (Invitation $record): string => sprintf(
                '%s for the inviter and %s for the new customer, at once. An account that is closed or frozen gets nothing.',
                LocaleFormat::money($record->inviter_cents, 'EUR', 'en'),
                LocaleFormat::money($record->invited_cents, 'EUR', 'en'),
            ))
            ->action(function (Invitation $record): void {
                if (app(InvitationRewards::class)->give($record, null, self::staff())) {
                    Notification::make()->success()->title('The credit is there, and both have an email about it.')->send();
                } else {
                    Notification::make()->danger()->title('Somebody else has decided this already.')->send();
                }
            });
    }

    public static function refuse(): Action
    {
        return Action::make('refuseInvitation')
            ->label('It doesn’t count')
            ->icon(Heroicon::OutlinedXMark)
            ->color('danger')
            ->visible(fn (Invitation $record): bool => in_array($record->status, [InvitationStatus::Waiting, InvitationStatus::Review], true))
            ->modalDescription('Nobody gets credit, and nobody is told.')
            ->schema([
                TextInput::make('why')->label('Why')->required()->maxLength(200)->helperText('Only staff see it.'),
            ])
            ->action(function (Invitation $record, array $data): void {
                app(InvitationRewards::class)->refuse($record, self::staff(), is_string($data['why'] ?? null) ? $data['why'] : '');
                Notification::make()->success()->title('It doesn’t count.')->send();
            });
    }

    private static function staff(): User
    {
        $user = Filament::auth()->user();

        abort_unless($user instanceof User && $user->is_staff, 403);

        return $user;
    }
}
