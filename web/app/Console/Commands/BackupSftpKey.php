<?php

namespace App\Console\Commands;

use App\Settings\Groups\BackupSettings;
use App\Settings\SettingsRepository;
use Illuminate\Console\Command;

/**
 * For infra/scripts/22-backups.sh (P04): the public half of the key the server signs in to SFTP storage with, so
 * Settings → Backups can show it to staff for the storage account.
 */
class BackupSftpKey extends Command
{
    protected $signature = 'backup:sftp-key {key : The public key, as "ssh-ed25519 AAAA… comment"}';

    protected $description = 'Remember the server\'s public SFTP key for Settings → Backups';

    public function handle(SettingsRepository $settings): int
    {
        $key = trim((string) $this->argument('key'));

        if (preg_match('#^ssh-ed25519 [A-Za-z0-9+/=]+( [\x20-\x7e]*)?$#', $key) !== 1) {
            $this->error('That isn’t an ssh-ed25519 public key.');

            return self::FAILURE;
        }

        $settings->set(BackupSettings::key(), BackupSettings::SFTP_PUBLIC_KEY, $key, null);
        $this->line('stored');

        return self::SUCCESS;
    }
}
