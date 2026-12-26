<?php

namespace App\Filament\Resources\BackupRuns\Pages;

use App\Backups\BackupProblem;
use App\Backups\Backups;
use App\Enums\BackupKind;
use App\Filament\Resources\BackupRuns\BackupRunResource;
use App\Models\User;
use App\Settings\Groups\BackupSettings;
use App\Support\ServerRole;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Filament\Support\Icons\Heroicon;

class ListBackupRuns extends ListRecords
{
    protected static string $resource = BackupRunResource::class;

    /**
     * Where the backups go and when, so the list explains itself.
     */
    public function getSubheading(): string
    {
        if (! ServerRole::ownsServer()) {
            return 'The server’s backups are run by '.ServerRole::owner().' now; this list is what '.app()->environment().' ran before.';
        }

        $settings = app(BackupSettings::class);

        return ($settings->enabled() ? 'Daily at '.$settings->scheduleTime().' UTC' : 'Switched off')
            .' · to '.($settings->storageLocation() ?? 'no storage set yet')
            .' · kept '.$settings->retentionDays().' days'
            .' · restore checked every '.config()->integer('northname.backups.restore_check_days').' days'
            .'. The server picks a request up within five minutes.';
    }

    protected function getHeaderActions(): array
    {
        return [
            $this->asks(Action::make('backUpNow'), BackupKind::Backup)
                ->label('Back up now')
                ->icon(Heroicon::OutlinedArrowUpOnSquareStack)
                ->modalDescription('The server collects the databases, secrets and source history and sends them, encrypted, to the storage in Settings → Backups.'),
            $this->asks(Action::make('checkRestoreNow'), BackupKind::RestoreCheck)
                ->label('Check the restore')
                ->icon(Heroicon::OutlinedArrowDownOnSquareStack)
                ->color('gray')
                ->modalDescription('The server restores the latest backup into scratch databases, compares them with the live ones and drops them again. Nothing live is touched.'),
            $this->asks(Action::make('testBackupStorage'), BackupKind::StorageTest)
                ->label('Test the storage')
                ->icon(Heroicon::OutlinedSignal)
                ->color('gray')
                ->modalDescription('The server signs in to the storage and opens the repository, creating it on first use. Nothing is backed up.'),
        ];
    }

    private function asks(Action $action, BackupKind $kind): Action
    {
        return $action
            ->requiresConfirmation()
            ->action(function () use ($kind): void {
                $staff = Filament::auth()->user();
                abort_unless($staff instanceof User, 403);

                try {
                    app(Backups::class)->request($kind, $staff);
                } catch (BackupProblem $problem) {
                    Notification::make()->warning()->title('Not asked')->body($problem->getMessage())->send();

                    return;
                }

                Notification::make()->success()->title('Asked: the server starts within five minutes.')->send();
            });
    }
}
