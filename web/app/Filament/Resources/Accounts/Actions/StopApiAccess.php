<?php

namespace App\Filament\Resources\Accounts\Actions;

use App\Api\Tokens\ApiTokens;
use App\Api\Webhooks\Webhooks;
use App\Models\Account;
use App\Models\ApiToken;
use App\Models\User;
use App\Models\WebhookEndpoint;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;

/**
 * Staff stop a token or a webhook of the customer API (P74) that harms the service, or that somebody else has got hold of. The
 * account's owners hear of it by email and can make a new one; an account that goes on doing harm is frozen.
 */
class StopApiAccess
{
    public static function revokeToken(): Action
    {
        return Action::make('revokeApiToken')
            ->label('Revoke an API token')
            ->icon(Heroicon::OutlinedKey)
            ->color('danger')
            ->modalDescription('For a token that harms the service or that somebody else has got hold of. It stops working at once, and the account’s owners are told by email.')
            ->visible(fn (Account $record): bool => $record->apiTokens()->exists())
            ->schema(fn (Account $record): array => [
                Select::make('token')
                    ->label('Token')
                    ->options($record->apiTokens()->with('user')->latest('id')->get()
                        ->mapWithKeys(fn (ApiToken $token): array => [$token->id => $token->name.' ('.($token->user->name ?? 'nobody').')'])->all())
                    ->required(),
                self::reason(),
            ])
            ->action(function (Account $record, array $data): void {
                app(ApiTokens::class)->revokeByStaff($record->apiTokens()->findOrFail((int) $data['token']), self::staff(), trim((string) ($data['reason'] ?? '')));
                Notification::make()->success()->title('The token no longer works.')->send();
            });
    }

    public static function removeWebhook(): Action
    {
        return Action::make('removeWebhook')
            ->label('Remove a webhook')
            ->icon(Heroicon::OutlinedBoltSlash)
            ->color('danger')
            ->modalDescription('For a webhook that harms the service or sends to a server it has no business with. Nothing more is sent there, its log goes too, and the account’s owners are told by email.')
            ->visible(fn (Account $record): bool => $record->webhooks()->exists())
            ->schema(fn (Account $record): array => [
                Select::make('webhook')
                    ->label('Webhook')
                    ->options($record->webhooks()->latest('id')->get()->mapWithKeys(fn (WebhookEndpoint $webhook): array => [$webhook->id => $webhook->host()])->all())
                    ->required(),
                self::reason(),
            ])
            ->action(function (Account $record, array $data): void {
                app(Webhooks::class)->deleteByStaff($record->webhooks()->findOrFail((int) $data['webhook']), self::staff(), trim((string) ($data['reason'] ?? '')));
                Notification::make()->success()->title('The webhook is removed.')->send();
            });
    }

    private static function reason(): Textarea
    {
        return Textarea::make('reason')
            ->label('Why')
            ->helperText('Kept in the audit log. The customer doesn’t see it.')
            ->required()
            ->maxLength(500);
    }

    private static function staff(): User
    {
        $user = Filament::auth()->user();

        abort_unless($user instanceof User && $user->is_staff, 403);

        return $user;
    }
}
