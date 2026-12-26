<?php

namespace App\Drills;

use App\Enums\DrillKind;
use App\Enums\DrillResult;
use App\Models\Drill;
use App\Models\User;
use App\Support\Audit;
use Carbon\CarbonImmutable;
use Illuminate\Support\Str;

/**
 * The record of recovery drills (P56, Admin → System → Drills). A backup nobody has restored from is a hope: docs/runbooks/drills.md
 * says how to practise, twice a year, and Our renewals reminds of it. ./northname writes down its rehearsals by itself
 * (`drill:record`).
 */
final class Drills
{
    public function record(DrillKind $kind, DrillResult $result, string $summary, ?string $notes = null, ?int $minutes = null, ?CarbonImmutable $on = null, ?User $by = null): Drill
    {
        $drill = Drill::create([
            'kind' => $kind,
            'result' => $result,
            'done_on' => ($on ?? CarbonImmutable::now('UTC'))->toDateString(),
            'minutes' => $minutes,
            'summary' => Str::limit(trim($summary), 240, '…'),
            'notes' => $notes === null || trim($notes) === '' ? null : trim($notes),
            'recorded_by' => $by?->id,
        ]);

        Audit::record('drill.recorded', $by, ['drill' => $drill->id, 'kind' => $kind->value, 'result' => $result->value]);

        return $drill;
    }

    /**
     * The last time the shop was brought back from its backup, in earnest or not.
     */
    public static function lastRecovery(): ?Drill
    {
        return Drill::query()
            ->whereIn('kind', array_map(fn (DrillKind $kind): string => $kind->value, array_filter(DrillKind::cases(), fn (DrillKind $kind): bool => $kind->provesRecovery())))
            ->whereNot('result', DrillResult::Failed->value)
            ->latest('done_on')
            ->latest('id')
            ->first();
    }
}
