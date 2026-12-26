<?php

namespace App\Models;

use App\Enums\RegistryBackend;
use App\Enums\RegistryCheckStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * One reconciliation run against one registry (P43): nightly, for one domain a Traficom poll message named, or when
 * staff ask.
 *
 * @property RegistryBackend $backend
 * @property RegistryCheckStatus $status
 * @property string $source
 * @property int $domains
 * @property int $checked
 * @property int $unreadable
 * @property int $differences
 * @property ?string $message
 * @property ?Carbon $started_at
 * @property ?Carbon $finished_at
 */
#[Fillable(['backend', 'source', 'status', 'domains', 'checked', 'unreadable', 'differences', 'message', 'started_at', 'finished_at'])]
class RegistryCheck extends Model
{
    public const NIGHTLY = 'nightly';

    public const POLL = 'poll';

    public const STAFF = 'staff';

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'backend' => RegistryBackend::class,
            'status' => RegistryCheckStatus::class,
            'domains' => 'integer',
            'checked' => 'integer',
            'unreadable' => 'integer',
            'differences' => 'integer',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }

    /**
     * @return HasMany<RegistryDrift, $this>
     */
    public function drifts(): HasMany
    {
        return $this->hasMany(RegistryDrift::class);
    }
}
