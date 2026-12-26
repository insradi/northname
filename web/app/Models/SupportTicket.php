<?php

namespace App\Models;

use App\Enums\SupportChannel;
use App\Enums\SupportTicketKind;
use App\Enums\SupportTicketStatus;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * A support request (P58): from the client area, where it carries the account (and optionally a domain and an order),
 * from the public form, or by email. Staff answer it in the admin. App\Helpdesk\SupportDesk runs every step.
 *
 * A request without an account came from someone who wasn't signed in: it never shows in any client area, whatever
 * email address it gives, and its answers carry a signed link instead (App\Helpdesk\SupportLinks).
 *
 * @property SupportTicketKind $kind
 * @property SupportTicketStatus $status
 * @property SupportChannel $channel
 * @property ?CarbonImmutable $respond_by
 * @property ?Carbon $last_message_at
 * @property ?Carbon $closed_at
 * @property ?Carbon $reminded_at
 * @property string $uuid
 * @property string $reply_token
 * @property string $name
 * @property string $email
 * @property string $locale
 * @property string $subject
 * @property ?string $domain_name
 * @property ?int $account_id
 * @property ?int $user_id
 * @property ?int $domain_id
 * @property ?int $order_id
 * @property ?int $assigned_to
 */
#[Fillable([
    'kind', 'channel', 'account_id', 'user_id', 'name', 'email', 'locale', 'subject', 'domain_id', 'domain_name', 'order_id',
    'status', 'assigned_to', 'respond_by', 'ip', 'last_message_at', 'reminded_at', 'closed_at', 'closed_by',
])]
class SupportTicket extends Model
{
    /** @var array<string, mixed> */
    protected $attributes = [
        'kind' => SupportTicketKind::Question->value,
    ];

    protected static function booted(): void
    {
        static::creating(function (SupportTicket $ticket): void {
            $ticket->uuid = (string) Str::uuid();
            // Goes into the reply address of the request's emails (support+token@...), so it is lower case: some mail
            // servers change the case of addresses on the way.
            $ticket->reply_token = Str::lower(Str::random(24));
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'kind' => SupportTicketKind::class,
            'status' => SupportTicketStatus::class,
            'channel' => SupportChannel::class,
            'respond_by' => 'immutable_datetime',
            'last_message_at' => 'datetime',
            'reminded_at' => 'datetime',
            'closed_at' => 'datetime',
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
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<Domain, $this>
     */
    public function domain(): BelongsTo
    {
        return $this->belongsTo(Domain::class);
    }

    /**
     * @return BelongsTo<Order, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function closedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by');
    }

    /**
     * Every message, oldest first; internal notes included.
     *
     * @return HasMany<SupportMessage, $this>
     */
    public function messages(): HasMany
    {
        return $this->hasMany(SupportMessage::class)->orderBy('id');
    }

    /**
     * What the customer and staff call it: "SR-000042".
     */
    public function reference(): string
    {
        return 'SR-'.str_pad((string) $this->getKey(), 6, '0', STR_PAD_LEFT);
    }

    /**
     * The request a reference names ("SR-000042", in any case), or null.
     */
    public static function findByReference(string $reference): ?self
    {
        return preg_match('/^SR-(\d{6,})$/i', trim($reference), $match) === 1
            ? self::query()->find((int) $match[1])
            : null;
    }

    public function isGuest(): bool
    {
        return $this->account_id === null;
    }

    /**
     * Waiting for our answer past its time.
     */
    public function isOverdue(?CarbonInterface $now = null): bool
    {
        return $this->status === SupportTicketStatus::Open
            && $this->respond_by !== null
            && $this->respond_by->lessThanOrEqualTo($now ?? now());
    }
}
