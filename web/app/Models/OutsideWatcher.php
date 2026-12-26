<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A machine that looks at the installation from outside (P56, outside/watch.sh), and when it last did. Null: not yet.
 *
 * @property string $name
 * @property ?Carbon $last_seen_at
 */
#[Fillable(['name', 'last_seen_at'])]
class OutsideWatcher extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['last_seen_at' => 'datetime'];
    }
}
