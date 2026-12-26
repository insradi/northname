<?php

namespace App\Filament\Resources\Domains\Actions;

use App\ClientArea\ClientAreaProblem;
use App\Enums\DomainStatus;
use App\Models\Domain;
use App\Models\User;
use App\Whois\WhoisPrivacy;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;

/**
 * Staff keep a holder out of the public record when the holder asks (P67): one who isn't the customer can't do it alone. There
 * is no way back here, because only an account's owner may say that a holder agrees to being public.
 */
class HideHolder
{
    public static function make(): Action
    {
        return Action::make('hideHolder')
            ->label('Hide the holder')
            ->icon(Heroicon::OutlinedEyeSlash)
            ->modalDescription('Switches WHOIS privacy on, so that the public record shows nothing about the holder. For a holder who asks for it: the account\'s owners can do it themselves on the domain\'s page. See docs/runbooks/holder-requests.md.')
            ->visible(fn (Domain $record): bool => $record->whois_privacy !== true && $record->status === DomainStatus::Active && WhoisPrivacy::offered($record->tld))
            ->schema([
                Textarea::make('reason')
                    ->label('The request, and how you checked who sent it')
                    ->helperText('Kept in the audit log.')
                    ->required()
                    ->maxLength(500),
            ])
            ->action(function (Domain $record, array $data, Action $action): void {
                $staff = Filament::auth()->user();
                abort_unless($staff instanceof User && $staff->is_staff, 403);

                try {
                    app(WhoisPrivacy::class)->hideByStaff($record, $staff, trim((string) ($data['reason'] ?? '')));
                } catch (ClientAreaProblem $problem) {
                    Notification::make()->danger()->title('Nothing was changed.')->body($problem->getMessage())->send();
                    $action->halt();

                    return;
                }

                Notification::make()->success()->title('On its way to the registry.')->send();
            });
    }
}
