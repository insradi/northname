<?php

namespace App\Models;

use App\Enums\WatchNews;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An email sent about a watched name (P65). Of each kind there is one in a round, which the table itself makes sure of.
 *
 * @property int $round
 * @property WatchNews $kind
 */
#[Fillable(['name_watch_id', 'round', 'kind'])]
class NameWatchNotice extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'round' => 'integer',
            'kind' => WatchNews::class,
        ];
    }

    /**
     * @return BelongsTo<NameWatch, $this>
     */
    public function watch(): BelongsTo
    {
        return $this->belongsTo(NameWatch::class, 'name_watch_id');
    }
}
