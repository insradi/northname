<?php

namespace App\Models;

use App\Enums\RegistryBackend;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['backend', 'message_id', 'domain_name', 'type', 'payload', 'received_at', 'processed_at'])]
class RegistryPollMessage extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'backend' => RegistryBackend::class,
            'payload' => 'array',
            'received_at' => 'datetime',
            'processed_at' => 'datetime',
        ];
    }
}
