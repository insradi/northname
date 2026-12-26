<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A name whose visitors are sent to another address (P61). Made and removed through App\Forwarding\WebForwards; the
 * service box does the sending.
 *
 * @property string $name Relative to the domain, "@" for the domain itself
 * @property string $host The name in full
 * @property string $target An http or https address, escaped
 * @property bool $permanent 301, otherwise 302
 * @property bool $keep_path What the visitor typed after the name goes along
 */
#[Fillable(['domain_id', 'name', 'host', 'target', 'permanent', 'keep_path'])]
class WebForward extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'permanent' => 'boolean',
            'keep_path' => 'boolean',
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
