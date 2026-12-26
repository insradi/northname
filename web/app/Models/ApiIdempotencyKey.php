<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * An Idempotency-Key of the customer API (P74) and the answer its first call got, for a day. Without a status the first
 * call is still running, or broke off.
 *
 * @property string $fingerprint
 * @property ?int $status
 * @property ?string $answer
 * @property ?Carbon $created_at
 */
#[Fillable(['account_id', 'key_hash', 'fingerprint', 'status', 'answer', 'created_at', 'finished_at'])]
#[Hidden(['answer'])]
class ApiIdempotencyKey extends Model
{
    public const UPDATED_AT = null;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => 'integer',
            // It may repeat a holder's address.
            'answer' => 'encrypted',
            'created_at' => 'datetime',
            'finished_at' => 'datetime',
        ];
    }
}
