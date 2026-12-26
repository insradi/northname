<?php

namespace App\Models;

use App\Enums\DomainContactRole;
use Illuminate\Database\Eloquent\Relations\Pivot;

/**
 * @property int $id
 * @property int $domain_id
 * @property int $contact_id
 * @property DomainContactRole $role
 */
class DomainContact extends Pivot
{
    protected $table = 'domain_contacts';

    public $incrementing = true;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'role' => DomainContactRole::class,
        ];
    }
}
