<?php

namespace App\Models;

use App\Enums\WebhookEventType;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Something that happened in an account, as its webhooks are told (P74): the body is kept as it is sent, so that every try
 * and every "Resend" says the same.
 *
 * @property string $uuid
 * @property int $account_id
 * @property WebhookEventType $type
 * @property string $payload
 * @property ?Carbon $created_at
 */
#[Fillable(['uuid', 'account_id', 'type', 'payload', 'created_at'])]
class WebhookEvent extends Model
{
    use HasUuids;

    public const UPDATED_AT = null;

    /**
     * @return list<string>
     */
    public function uniqueIds(): array
    {
        return ['uuid'];
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => WebhookEventType::class,
            'created_at' => 'datetime',
        ];
    }

    /**
     * @return HasMany<WebhookDelivery, $this>
     */
    public function deliveries(): HasMany
    {
        return $this->hasMany(WebhookDelivery::class);
    }
}
