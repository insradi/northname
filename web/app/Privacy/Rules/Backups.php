<?php

namespace App\Privacy\Rules;

use App\Privacy\Period;
use App\Privacy\RetentionRule;
use App\Settings\Groups\BackupSettings;
use Carbon\CarbonImmutable;

/**
 * The off-site backups (P04): encrypted copies of the databases, so of everything the rules above keep. Each backup is
 * kept for Settings → Backups → "Keep backups for" and then removed by restic on the server (infra/scripts/22), not
 * here; what another rule deletes lingers in the backups until then.
 */
final class Backups implements RetentionRule
{
    public function key(): string
    {
        return 'backups';
    }

    public function data(): string
    {
        return __('Copies of everything above in our encrypted off-site backups');
    }

    public function period(): string
    {
        return __(':period after each backup is made, so what a rule above deletes stays in the backups until then', ['period' => Period::days(app(BackupSettings::class)->retentionDays())]);
    }

    public function reason(): string
    {
        return __('To bring the service back after a breakdown, a mistake or an attack.');
    }

    public function apply(CarbonImmutable $now): int
    {
        // restic forgets and prunes old backups on the server after each backup (northname-backup).
        return 0;
    }
}
