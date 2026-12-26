<?php

namespace App\Filament\Pages\Settings;

use App\Backups\BackupProblem;
use App\Backups\Backups;
use App\Enums\BackupKind;
use App\Models\User;
use App\Settings\Groups\BackupSettings;
use App\Settings\SettingsRepository;
use App\Support\Audit;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Forms\Components\OneTimeCodeInput;
use Filament\Forms\Components\Textarea;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;
use Illuminate\Support\Facades\Cache;

/**
 * Backups need a recovery kit kept offline: the encrypted settings depend on APP_KEY, and the backups (which contain
 * the database holding the backup credentials) can't be restored without the repository password.
 */
class ManageBackupSettings extends SettingsPage
{
    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArchiveBox;

    protected static ?int $navigationSort = 4;

    protected static ?string $slug = 'settings/backups';

    protected static function group(): string
    {
        return BackupSettings::class;
    }

    /**
     * Backups can't be switched on before the recovery kit is kept offline. The kit shows the repository password, so
     * that has to be saved first: everything is stored except the switch. Refusing the whole save left no way forward.
     */
    protected function beforeSave(array $state, Action $action): array
    {
        if ((bool) ($state['enabled'] ?? false) && app(BackupSettings::class)->recoveryKitConfirmedAt() === null) {
            $state['enabled'] = $this->data['enabled'] = false;

            Notification::make()
                ->warning()
                ->title(__('Backups stay off until the recovery kit is saved offline'))
                ->body(__('Everything else on this page is saved. Next: "Show recovery kit", keep it outside this server, then "I have saved the recovery kit offline". After that, switch backups on and save again.'))
                ->persistent()
                ->send();
        }

        return $state;
    }

    /**
     * A real test (P04): the server signs in to the storage and opens the repository, within five minutes. The answer
     * appears in Admin → System → Backups.
     */
    protected function testConnection(): void
    {
        try {
            app(Backups::class)->request(BackupKind::StorageTest, $this->staff());
        } catch (BackupProblem $problem) {
            Notification::make()->warning()->title(__('Storage not tested'))->body($problem->getMessage())->persistent()->send();

            return;
        }

        Notification::make()
            ->success()
            ->title(__('Storage test asked for'))
            ->body(__('The server signs in to the storage within five minutes; the answer appears in System → Backups.'))
            ->persistent()
            ->send();
    }

    protected function extraHeaderActions(): array
    {
        return [
            Action::make('showSftpKey')
                ->label(__('Show the server\'s SFTP key'))
                ->color('gray')
                ->modalHeading(__('The server\'s SFTP key'))
                ->modalDescription(fn (): string => app(BackupSettings::class)->sftpPublicKey() === null
                    ? __('There is none yet: infra/scripts/22-backups.sh makes it on the server and registers it here.')
                    : __('For SFTP storage: add this public key to the backup account\'s authorized_keys on the SFTP server. It is only the public half; the private key never leaves the server.'))
                ->schema([
                    Textarea::make('key')
                        ->hiddenLabel()
                        ->rows(3)
                        ->readOnly()
                        ->default(fn (): ?string => app(BackupSettings::class)->sftpPublicKey()),
                ])
                ->modalSubmitAction(false)
                ->modalCancelActionLabel(__('Close')),

            Action::make('showRecoveryKit')
                ->label(__('Show recovery kit'))
                ->color('warning')
                ->modalHeading(__('Show the recovery kit'))
                ->modalDescription(__('It is shown once, in a notification. Store it outside this server, e.g. in a password manager or on paper.'))
                ->schema([
                    OneTimeCodeInput::make('code')
                        ->label(__('Authenticator code'))
                        ->required(),
                ])
                ->action(function (array $data, Action $action): void {
                    $user = $this->staff();

                    if (! $this->codeIsValid((string) ($data['code'] ?? ''), $user)) {
                        Notification::make()->danger()->title(__('That code is not valid.'))->send();
                        $action->halt();
                    }

                    $backups = app(BackupSettings::class);

                    if (blank($backups->value('restic_password'))) {
                        Notification::make()->danger()->title(__('Fill in the backup repository password and save first: the kit contains it.'))->send();
                        $action->halt();
                    }

                    Cache::put($this->recoveryKitViewedKey($user), true, now()->addMinutes(30));
                    Audit::record('settings.recovery_kit_viewed', $user, ['group' => BackupSettings::key()]);

                    Notification::make()
                        ->warning()
                        ->persistent()
                        ->title(__('Recovery kit: store this offline'))
                        ->body(implode(' | ', [
                            'APP_KEY: '.(string) config('app.key'),
                            __('Backup repository password').': '.$backups->resticPassword(),
                            __('Storage').': '.($backups->storageLocation() ?? __('not configured yet')),
                            // Whoever opens the kit after losing everything has nothing else to read (migration.md, "Everything is lost").
                            __('If everything is lost: on any computer, restore the latest snapshot from that storage with restic, then run "git clone source-history.bundle" on the file in it. The clone holds all of :brand; project/docs/runbooks/migration.md says how to go on.'),
                        ]))
                        ->send();
                }),

            Action::make('confirmRecoveryKit')
                ->label(__('I have saved the recovery kit offline'))
                ->color('gray')
                ->requiresConfirmation()
                ->action(function (Action $action): void {
                    $user = $this->staff();

                    if (! (bool) Cache::pull($this->recoveryKitViewedKey($user))) {
                        Notification::make()->danger()->title(__('Show the recovery kit first (within the last 30 minutes).'))->send();
                        $action->halt();
                    }

                    app(SettingsRepository::class)->set(
                        BackupSettings::key(),
                        BackupSettings::RECOVERY_KIT_CONFIRMED_AT,
                        now()->toIso8601String(),
                        $user,
                    );
                    Audit::record('settings.recovery_kit_confirmed', $user, ['group' => BackupSettings::key()]);

                    Notification::make()->success()->title(__('Recovery kit confirmed. Backups can now be enabled.'))->send();
                }),
        ];
    }

    private function recoveryKitViewedKey(User $user): string
    {
        return 'northname.recovery-kit-viewed.'.$user->getKey();
    }
}
