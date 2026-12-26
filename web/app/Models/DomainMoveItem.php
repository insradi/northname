<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A domain in a DomainMove (P66).
 *
 * @property string $domain_name ASCII
 */
#[Fillable(['domain_move_id', 'domain_id', 'domain_name'])]
class DomainMoveItem extends Model
{
    /**
     * @return BelongsTo<DomainMove, $this>
     */
    public function move(): BelongsTo
    {
        return $this->belongsTo(DomainMove::class, 'domain_move_id');
    }

    /**
     * @return BelongsTo<Domain, $this>
     */
    public function domain(): BelongsTo
    {
        return $this->belongsTo(Domain::class);
    }
}
