<?php

namespace App\Models;

use App\Enums\BackupKind;
use App\Enums\BackupRunStatus;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One piece of backup work (P04): a backup, a storage test or a restore check, asked for by the schedule or by staff,
 * done by the root timer on server (App\Backups\Backups) and reported back here.
 *
 * @property BackupKind $kind
 * @property BackupRunStatus $status
 * @property string $trigger
 * @property ?int $requested_by
 * @property ?Carbon $started_at
 * @property ?Carbon $finished_at
 * @property ?string $snapshot
 * @property ?int $bytes
 * @property ?int $files
 * @property ?int $seconds
 * @property ?array<string, mixed> $details
 * @property ?string $error
 * @property Carbon $created_at
 */
#[Fillable(['kind', 'status', 'trigger', 'requested_by', 'started_at', 'finished_at', 'snapshot', 'bytes', 'files', 'seconds', 'details', 'error'])]
class BackupRun extends Model
{
    public const SCHEDULE = 'schedule';

    public const STAFF = 'staff';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kind' => BackupKind::class,
            'status' => BackupRunStatus::class,
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
            'bytes' => 'integer',
            'files' => 'integer',
            'seconds' => 'integer',
            'details' => 'array',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function requester(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function isFinished(): bool
    {
        return in_array($this->status, [BackupRunStatus::Succeeded, BackupRunStatus::Failed], true);
    }
}
