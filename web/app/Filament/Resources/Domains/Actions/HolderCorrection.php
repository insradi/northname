<?php

namespace App\Filament\Resources\Domains\Actions;

use App\ClientArea\ClientAreaProblem;
use App\ClientArea\HolderDetails;
use App\Enums\DomainContactRole;
use App\Models\Contact;
use App\Models\Domain;
use App\Models\User;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;

/**
 * Staff correct a holder's name, email address, country, address or phone when the holder asks (P53): registrars must
 * keep the registry's details current on request (M68 § 3.4, Traficom's registrar guide 1.3.1, ICANN RAA 3.7.7.1).
 * The same holder only; a different person or organisation follows docs/runbooks/holder-requests.md.
 */
class HolderCorrection
{
    public static function make(): Action
    {
        return Action::make('correctHolder')
            ->label('Correct holder details')
            ->icon(Heroicon::OutlinedIdentification)
            ->modalDescription('For the same holder only, on their request: a corrected name, a new email address, a move. A different person or organisation is a change of holder, which follows docs/runbooks/holder-requests.md. The details go to the registries of every domain this holder has, the owners and technical members are told, and a new email address for .fi or .ax gets a confirmation link.')
            ->visible(fn (Domain $record): bool => self::holder($record) !== null)
            ->fillForm(fn (Domain $record): array => self::holder($record)?->only(HolderDetails::STAFF_CORRECTABLE) ?? [])
            ->schema([
                TextInput::make('first_name')->label('First name')->required()->maxLength(100),
                TextInput::make('last_name')->label('Last name')->maxLength(100),
                TextInput::make('organization')->label('Organisation')->maxLength(255),
                TextInput::make('email')->email()->required()->maxLength(254),
                TextInput::make('phone')->required()->maxLength(40),
                TextInput::make('address_line1')->label('Street address')->required()->maxLength(255),
                TextInput::make('address_line2')->label('Address line 2')->maxLength(255),
                TextInput::make('postal_code')->label('Postcode')->required()->maxLength(20),
                TextInput::make('city')->required()->maxLength(100),
                TextInput::make('state')->label('State or region')->maxLength(100),
                TextInput::make('country_code')->label('Country (two letters, e.g. FI)')->required()->length(2),
                Textarea::make('reason')
                    ->label('The request, and how you checked who sent it')
                    ->helperText('Kept in the audit log. Check the requester as for a two-factor recovery (docs/runbooks/account-recovery.md).')
                    ->required()
                    ->maxLength(1000),
            ])
            ->action(function (Domain $record, array $data, Action $action): void {
                $holder = self::holder($record);

                if (! $holder instanceof Contact) {
                    return;
                }

                try {
                    $queued = app(HolderDetails::class)->correctByStaff($holder, self::staff(), $data, trim((string) ($data['reason'] ?? '')));
                } catch (ClientAreaProblem|ValidationException $problem) {
                    Notification::make()
                        ->danger()
                        ->title('The details were not changed.')
                        ->body($problem instanceof ValidationException ? implode(' ', Arr::flatten($problem->errors())) : $problem->getMessage())
                        ->send();
                    $action->halt();

                    return;
                }

                Notification::make()
                    ->success()
                    ->title($queued === 0 ? 'Nothing changed.' : sprintf('Corrected. %d domain(s) are being updated at the registry.', $queued))
                    ->send();
            });
    }

    private static function holder(Domain $domain): ?Contact
    {
        return $domain->contacts()->wherePivot('role', DomainContactRole::Registrant->value)->first();
    }

    private static function staff(): User
    {
        $user = Filament::auth()->user();

        abort_unless($user instanceof User && $user->is_staff, 403);

        return $user;
    }
}
