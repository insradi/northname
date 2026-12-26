<?php

namespace App\Models;

use App\Enums\DriftField;
use App\Enums\DriftStatus;
use App\Enums\RegistryBackend;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A difference between a registry and Northname's record (P43): what Northname has (`ours`) and what the registry
 * says (`theirs`), in the shapes App\Registry\Reconciliation\DriftDetector gives them.
 *
 * @property RegistryBackend $backend
 * @property DriftField $field
 * @property DriftStatus $status
 * @property string $domain_name
 * @property ?string $detail
 * @property ?string $note
 */
#[Fillable([
    'backend', 'domain_id', 'domain_name', 'field', 'ours', 'theirs', 'status', 'detail', 'registry_check_id',
    'detected_at', 'last_seen_at', 'closed_at', 'closed_by', 'note',
])]
class RegistryDrift extends Model
{
    use HasUuids;

    /**
     * @return list<string>
     */
    public function uniqueIds(): array
    {
        return ['uuid'];
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'backend' => RegistryBackend::class,
            'field' => DriftField::class,
            'status' => DriftStatus::class,
            'ours' => 'json',
            'theirs' => 'json',
            'detected_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'closed_at' => 'datetime',
        ];
    }

    public function isOpen(): bool
    {
        return $this->status === DriftStatus::Open;
    }

    /**
     * @return BelongsTo<Domain, $this>
     */
    public function domain(): BelongsTo
    {
        return $this->belongsTo(Domain::class);
    }

    /**
     * @return BelongsTo<RegistryCheck, $this>
     */
    public function check(): BelongsTo
    {
        return $this->belongsTo(RegistryCheck::class, 'registry_check_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function closedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by');
    }
}
