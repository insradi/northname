<?php

namespace App\Console\Commands;

use App\Backups\BackupProblem;
use App\Backups\Backups;
use App\Enums\BackupKind;
use App\Settings\Groups\BackupSettings;
use App\Settings\SettingsRepository;
use App\Settings\SettingType;
use App\Support\Audit;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;

/**
 * Settings → Backups from the server's own console, for ./northname, which asks for the storage during an
 * installation. The answers come on standard input as KEY=value lines, so a password never shows in a process list.
 * Only root can run this, and root can read the settings anyway; the change is audited by name like any other. The
 * recovery kit and the switch stay in the admin: nothing here can turn backups on.
 */
class BackupConfigure extends Command
{
    /** What may be set here: the storage and its schedule, never the switch or the kit. */
    private const KEYS = [
        'target', 's3_endpoint', 's3_region', 's3_bucket', 's3_access_key', 's3_secret_key', 'sftp_host', 'sftp_port',
        'sftp_username', 'sftp_path', 'sftp_host_key', 'restic_password', 'retention_days', 'schedule_time',
    ];

    protected $signature = 'backup:configure
        {--from=php://stdin : Where the KEY=value lines come from}
        {--test : Save nothing, only ask for a test of the storage that is set up}';

    protected $description = 'For ./northname: save the off-site backup storage from standard input and ask for a test of it';

    public function handle(SettingsRepository $settings, Backups $backups): int
    {
        if ($this->option('test') !== true && ! $this->save($settings)) {
            return self::FAILURE;
        }

        try {
            $run = $backups->request(BackupKind::StorageTest, null);
        } catch (BackupProblem $problem) {
            $this->error($problem->getMessage());

            return self::FAILURE;
        }

        $this->line('storage test asked for: run '.$run->id);

        return self::SUCCESS;
    }

    private function save(SettingsRepository $settings): bool
    {
        $values = $this->read((string) $this->option('from'));
        $rules = [];

        // "-" says the storage has no region. Leaving the line out would keep the region of the storage before it.
        $noRegion = ($values['s3_region'] ?? null) === '-';

        if ($noRegion) {
            unset($values['s3_region']);
        }

        foreach ($values as $key => $value) {
            $definition = BackupSettings::definition($key);
            $rules[$key] = [...$definition->rules, match ($definition->type) {
                SettingType::Integer => 'integer',
                SettingType::Url => 'url',
                SettingType::Select => 'in:'.implode(',', array_keys($definition->options)),
                default => 'string',
            }];
        }

        $validator = Validator::make($values, $rules);

        if ($values === [] || $validator->fails()) {
            $this->error($values === [] ? 'Nothing to save came in.' : 'Not saved: '.implode(' ', $validator->errors()->all()));

            return false;
        }

        foreach ($values as $key => $value) {
            $definition = BackupSettings::definition($key);
            $settings->set(BackupSettings::key(), $key, $definition->type === SettingType::Integer ? (int) $value : $value, null, $definition->isSecret());
        }

        if ($noRegion && $settings->has(BackupSettings::key(), 's3_region')) {
            $settings->forget(BackupSettings::key(), 's3_region', null);
            $this->line('cleared: s3_region');
        }

        Audit::record('settings.changed', null, ['group' => BackupSettings::key(), 'keys' => array_keys($values), 'through' => './northname']);
        $this->line('saved: '.implode(', ', array_keys($values)));

        return true;
    }

    /**
     * @return array<string, string>
     */
    private function read(string $from): array
    {
        $values = [];

        foreach (preg_split('/\R/', (string) file_get_contents($from)) ?: [] as $line) {
            $key = strtolower(trim(str_replace("\u{FEFF}", '', strstr($line, '=', true) ?: '')));
            $value = trim(substr($line, strlen((string) strstr($line, '=', true)) + 1));

            if (in_array($key, self::KEYS, true) && $value !== '') {
                $values[$key] = $value;
            }
        }

        return $values;
    }
}
