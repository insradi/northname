<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One kind of error at one place, and how often somebody ran into it (P73). App\Monitoring\ErrorPages writes it,
 * App\Monitoring\Checks\AppErrors tells staff and forgets the old ones.
 *
 * @property string $fingerprint
 * @property string $place
 * @property string $error
 * @property int $times
 * @property Carbon $first_at
 * @property Carbon $last_at
 */
#[Fillable(['fingerprint', 'place', 'error', 'times', 'first_at', 'last_at'])]
class ErrorPage extends Model
{
    public $timestamps = false;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'times' => 'integer',
            'first_at' => 'datetime',
            'last_at' => 'datetime',
        ];
    }
}
