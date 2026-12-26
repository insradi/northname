<?php

namespace App\Models;

use App\Enums\HealthSeverity;
use App\Health\Finding;
use App\Health\HealthReport;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A domain's latest health check (P64): its status, what it found (codes and facts), when it ran, and whether a
 * customer has asked for another that hasn't run yet.
 *
 * @property HealthSeverity|null $status
 * @property Carbon|null $checked_at
 * @property Carbon|null $requested_at
 */
#[Fillable(['domain_id', 'status', 'findings', 'checked_at', 'duration_ms', 'requested_at', 'requested_by'])]
class DomainHealthCheck extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => HealthSeverity::class,
            'findings' => 'array',
            'checked_at' => 'datetime',
            'requested_at' => 'datetime',
            'duration_ms' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<Domain, $this>
     */
    public function domain(): BelongsTo
    {
        return $this->belongsTo(Domain::class);
    }

    /**
     * The findings as they were stored; null before the first check.
     */
    public function report(): ?HealthReport
    {
        $stored = $this->getAttribute('findings');

        if (! is_array($stored) || $this->checked_at === null) {
            return null;
        }

        $findings = [];

        foreach ($stored as $data) {
            $finding = Finding::fromArray($data);

            if ($finding !== null) {
                $findings[] = $finding;
            }
        }

        return new HealthReport($findings);
    }
}
