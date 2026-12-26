<?php

namespace App\Models;

use App\Enums\WebhookEventType;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * An address of a customer's that hears about what happens in their account (P74, App\Api\Webhooks).
 *
 * @property int $id
 * @property string $uuid
 * @property int $account_id
 * @property string $url
 * @property list<string> $events
 * @property string $secret
 * @property ?string $previous_secret
 * @property ?Carbon $previous_secret_until
 * @property bool $enabled
 * @property ?Carbon $failing_since
 * @property ?Carbon $switched_off_at
 * @property ?Carbon $last_delivered_at
 */
#[Fillable([
    'account_id', 'created_by', 'url', 'events', 'secret', 'previous_secret', 'previous_secret_until', 'enabled',
    'failing_since', 'switched_off_at', 'last_delivered_at',
])]
#[Hidden(['secret', 'previous_secret'])]
class WebhookEndpoint extends Model
{
    use HasUuids;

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
            'events' => 'array',
            'secret' => 'encrypted',
            'previous_secret' => 'encrypted',
            'previous_secret_until' => 'datetime',
            'enabled' => 'boolean',
            'failing_since' => 'datetime',
            'switched_off_at' => 'datetime',
            'last_delivered_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Account, $this>
     */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /**
     * @return HasMany<WebhookDelivery, $this>
     */
    public function deliveries(): HasMany
    {
        return $this->hasMany(WebhookDelivery::class);
    }

    public function listensTo(WebhookEventType $type): bool
    {
        return in_array($type->value, $this->events, true);
    }

    /**
     * The host it is at, which is what people tell their webhooks apart by.
     */
    public function host(): string
    {
        return (string) parse_url($this->url, PHP_URL_HOST);
    }
}
