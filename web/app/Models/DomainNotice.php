<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * An email (or a staff notice) sent about a domain's expiry (P42). One per kind and expiry date: a renewal moves the
 * expiry date, and the next year's notices start again.
 */
#[Fillable(['domain_id', 'kind', 'expires_on', 'recipients'])]
class DomainNotice extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'expires_on' => 'date',
            'recipients' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<Domain, $this>
     */
    public function domain(): BelongsTo
    {
        return $this->belongsTo(Domain::class);
    }
}
