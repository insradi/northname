<?php

namespace App\Settings\Groups;

use App\Settings\SettingDefinition;
use App\Settings\SettingsGroup;
use App\Settings\SettingType;
use Illuminate\Support\Carbon;

class BackupSettings extends SettingsGroup
{
    public const RECOVERY_KIT_CONFIRMED_AT = 'recovery_kit_confirmed_at';

    /** The public half of the key the server signs in to the SFTP storage with (P04, made by 22-backups.sh). */
    public const SFTP_PUBLIC_KEY = 'sftp_public_key';

    public static function key(): string
    {
        return 'backups';
    }

    public static function label(): string
    {
        return __('Backups');
    }

    public static function definitions(): array
    {
        return [
            new SettingDefinition(
                'enabled',
                __('Backups enabled'),
                SettingType::Boolean,
                'Schedule',
                default: false,
                help: __('Comes last: save the storage and its password, keep the recovery kit offline ("Show recovery kit") and confirm it, then switch this on.'),
            ),
            new SettingDefinition('schedule_time', __('Daily at (UTC, HH:MM)'), SettingType::Text, 'Schedule', default: '03:30', rules: ['regex:/^([01]\d|2[0-3]):[0-5]\d$/']),
            new SettingDefinition('retention_days', __('Keep backups for (days)'), SettingType::Integer, 'Schedule', default: 30, rules: ['integer', 'between:1,3650']),
            new SettingDefinition('target', __('Storage type'), SettingType::Select, 'Storage', default: 's3', options: [
                's3' => __('S3-compatible object storage'),
                'sftp' => __('SFTP server'),
            ]),
            // The server's backup program (22-backups.sh) runs as root and takes only a plain address and name, so this form does too.
            new SettingDefinition('s3_endpoint', __('S3 endpoint URL'), SettingType::Url, 'Storage', rules: ['url:https', 'regex:#^https://[A-Za-z0-9][A-Za-z0-9.-]*(:\d+)?/?$#D']),
            new SettingDefinition('s3_region', __('S3 region'), SettingType::Text, 'Storage'),
            new SettingDefinition('s3_bucket', __('S3 bucket'), SettingType::Text, 'Storage', rules: ['regex:#^[A-Za-z0-9][A-Za-z0-9._-]*(/[A-Za-z0-9][A-Za-z0-9._-]*)*$#D']),
            new SettingDefinition('s3_access_key', __('S3 access key ID'), SettingType::Text, 'Storage'),
            new SettingDefinition('s3_secret_key', __('S3 secret access key'), SettingType::Secret, 'Storage'),
            // Host, username and path end up in the server's ssh command, so the form takes only what 22-backups.sh does.
            // Hosting panels often name their SFTP users user@domain.
            new SettingDefinition('sftp_host', __('SFTP host'), SettingType::Text, 'Storage', rules: ['regex:/^[A-Za-z0-9][A-Za-z0-9.-]*$/']),
            new SettingDefinition('sftp_port', __('SFTP port'), SettingType::Integer, 'Storage', default: 22, rules: ['integer', 'between:1,65535']),
            new SettingDefinition('sftp_username', __('SFTP username'), SettingType::Text, 'Storage', rules: ['regex:/^[A-Za-z0-9._][A-Za-z0-9._@-]*$/']),
            new SettingDefinition('sftp_path', __('SFTP path'), SettingType::Text, 'Storage', help: __('A folder in the login\'s home folder, for example "northname". With a slash in front it starts at the top of the storage server\'s disk, where most accounts may not write.'), rules: ['regex:#^[A-Za-z0-9._/~][A-Za-z0-9._/~-]*$#']),
            new SettingDefinition('sftp_host_key', __('SFTP server host key'), SettingType::Text, 'Storage', help: __('The SFTP server\'s public host key, one line as ssh-keyscan prints it (for example "ssh-ed25519 AAAA…"). Compare its fingerprint with the one your provider publishes: the backup refuses any other key. The server signs in with its own key: "Show the server\'s SFTP key" above.')),
            new SettingDefinition(self::SFTP_PUBLIC_KEY, __('The server\'s SFTP key'), SettingType::Text, 'Storage', internal: true),
            new SettingDefinition(
                'restic_password',
                __('Backup repository password'),
                SettingType::Secret,
                'Storage',
                required: true,
                help: __('Encrypts the backups. Without it (and APP_KEY) the backups cannot be restored: keep the recovery kit offline.'),
            ),
            new SettingDefinition(self::RECOVERY_KIT_CONFIRMED_AT, __('Recovery kit saved offline at'), SettingType::Text, 'Recovery kit', internal: true),
        ];
    }

    public function enabled(): bool
    {
        return $this->bool('enabled');
    }

    public function target(): string
    {
        return $this->string('target') ?? 's3';
    }

    public function resticPassword(): string
    {
        return $this->requiredString('restic_password');
    }

    /**
     * The time of the daily backup, HH:MM in UTC.
     */
    public function scheduleTime(): string
    {
        return $this->string('schedule_time') ?? '03:30';
    }

    public function retentionDays(): int
    {
        return $this->int('retention_days') ?? 30;
    }

    /**
     * The settings the chosen storage still needs, by label (P04).
     *
     * @return list<string>
     */
    public function missingStorage(): array
    {
        $needed = $this->target() === 'sftp'
            ? ['sftp_host', 'sftp_username', 'sftp_path', 'sftp_host_key']
            : ['s3_endpoint', 's3_bucket', 's3_access_key', 's3_secret_key'];
        $missing = [];

        foreach ([...$needed, 'restic_password'] as $key) {
            if ($this->string($key) === null) {
                $missing[] = static::definition($key)->label;
            }
        }

        if ($this->target() === 'sftp' && $this->sftpPublicKey() === null) {
            $missing[] = __('The server\'s SFTP key (run infra/scripts/22-backups.sh)');
        }

        return $missing;
    }

    public function s3Endpoint(): string
    {
        return rtrim($this->requiredString('s3_endpoint'), '/');
    }

    public function s3Region(): ?string
    {
        return $this->string('s3_region');
    }

    public function s3Bucket(): string
    {
        return $this->requiredString('s3_bucket');
    }

    public function s3AccessKey(): string
    {
        return $this->requiredString('s3_access_key');
    }

    public function s3SecretKey(): string
    {
        return $this->requiredString('s3_secret_key');
    }

    public function sftpHost(): string
    {
        return $this->requiredString('sftp_host');
    }

    public function sftpPort(): int
    {
        return $this->int('sftp_port') ?? 22;
    }

    public function sftpUsername(): string
    {
        return $this->requiredString('sftp_username');
    }

    public function sftpPath(): string
    {
        return $this->requiredString('sftp_path');
    }

    /**
     * The SFTP server's host key as "type base64", whatever else was pasted around it (a host name, a comment).
     */
    public function sftpHostKey(): string
    {
        $words = preg_split('/\s+/', trim($this->requiredString('sftp_host_key'))) ?: [];

        foreach ($words as $index => $word) {
            if (preg_match('/^(ssh-|ecdsa-|sk-)/', $word) === 1 && isset($words[$index + 1])) {
                return $word.' '.$words[$index + 1];
            }
        }

        return trim($this->requiredString('sftp_host_key'));
    }

    public function sftpPublicKey(): ?string
    {
        return $this->string(self::SFTP_PUBLIC_KEY);
    }

    public function recoveryKitConfirmedAt(): ?Carbon
    {
        $value = $this->string(self::RECOVERY_KIT_CONFIRMED_AT);

        return $value !== null ? Carbon::parse($value) : null;
    }

    /**
     * Where the backups live, for the recovery kit (no credentials), written the way restic reads it: after the port,
     * one slash starts in the login's home folder and two at the top of the storage server's disk.
     */
    public function storageLocation(): ?string
    {
        if ($this->target() === 'sftp') {
            $host = $this->string('sftp_host');

            return $host === null ? null : 'sftp://'.$this->string('sftp_username').'@'.$host.':'.($this->int('sftp_port') ?? 22).'/'.$this->string('sftp_path');
        }

        $bucket = $this->string('s3_bucket');

        return $bucket === null ? null : rtrim((string) $this->string('s3_endpoint'), '/').'/'.$bucket;
    }
}
