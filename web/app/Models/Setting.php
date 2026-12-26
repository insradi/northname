<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One stored setting. `value` holds ciphertext only: use App\Settings\SettingsRepository, never this model directly.
 */
#[Fillable(['group', 'key', 'value', 'fingerprint', 'updated_by'])]
#[Hidden(['value'])]
class Setting extends Model
{
    /**
     * @return BelongsTo<User, $this>
     */
    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }
}
