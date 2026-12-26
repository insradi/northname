<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One domain of a BulkRun (P66). It waits its turn until it is done, handed to the registry, or refused with a reason.
 *
 * @property string $domain_name ASCII
 * @property ?Carbon $done_at Done here, with nothing for a registry to do
 * @property ?string $problem
 */
#[Fillable(['bulk_run_id', 'domain_id', 'domain_name', 'registry_operation_id', 'done_at', 'problem'])]
class BulkRunItem extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['done_at' => 'datetime'];
    }

    /**
     * @return BelongsTo<BulkRun, $this>
     */
    public function run(): BelongsTo
    {
        return $this->belongsTo(BulkRun::class, 'bulk_run_id');
    }

    /**
     * @return BelongsTo<Domain, $this>
     */
    public function domain(): BelongsTo
    {
        return $this->belongsTo(Domain::class);
    }

    /**
     * @return BelongsTo<RegistryOperation, $this>
     */
    public function registryOperation(): BelongsTo
    {
        return $this->belongsTo(RegistryOperation::class);
    }

    public function isWaiting(): bool
    {
        return $this->done_at === null && $this->problem === null && $this->getAttribute('registry_operation_id') === null;
    }
}
