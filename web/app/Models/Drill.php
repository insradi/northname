<?php

namespace App\Models;

use App\Enums\DrillKind;
use App\Enums\DrillResult;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One recovery drill, or a recovery for real (P56, App\Drills\Drills): what was done, how it went and what was learned. A record,
 * so it stays as it was written; whoever got it wrong writes another one. Without a person: ./northname wrote it.
 *
 * @property DrillKind $kind
 * @property DrillResult $result
 * @property CarbonImmutable $done_on
 * @property ?int $minutes
 * @property string $summary
 * @property ?string $notes
 */
#[Fillable(['kind', 'result', 'done_on', 'minutes', 'summary', 'notes', 'recorded_by'])]
class Drill extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kind' => DrillKind::class,
            'result' => DrillResult::class,
            'done_on' => 'immutable_date',
            'minutes' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function recorder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by');
    }

    /**
     * How long it took, as people say it: "1 h 35 min".
     */
    public function duration(): ?string
    {
        if ($this->minutes === null) {
            return null;
        }

        $hours = intdiv($this->minutes, 60);

        return trim(($hours > 0 ? "{$hours} h " : '').($this->minutes % 60 > 0 || $hours === 0 ? ($this->minutes % 60).' min' : ''));
    }
}
