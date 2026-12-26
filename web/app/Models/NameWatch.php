<?php

namespace App\Models;

use App\Enums\WatchEnd;
use App\Enums\WatchStage;
use Carbon\CarbonImmutable;
use Database\Factories\NameWatchFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A name somebody else has, which an account has us watch (P65). Started and stopped through App\NameWatch\NameWatches;
 * what the looks see is written by App\NameWatch\WatchProgress.
 *
 * @property string $domain ASCII, lower case
 * @property WatchStage $stage What the last look saw
 * @property ?CarbonImmutable $stage_since
 * @property ?WatchStage $doubted_stage A change seen once, which the next look has to confirm
 * @property ?CarbonImmutable $expires_at
 * @property ?CarbonImmutable $free_from When anyone may register it if nobody renews it, where the registry's rules fix the day
 * @property bool $premium The registry asks a price of its own for it
 * @property int $round Goes up when a name that was about to become free is kept after all, so each email can go out again
 * @property ?CarbonImmutable $looked_at The last look that learned something
 * @property ?CarbonImmutable $next_look_at
 * @property ?string $problem Why the last look learned nothing, for staff
 * @property ?CarbonImmutable $ends_at
 * @property ?CarbonImmutable $reminded_at
 * @property ?CarbonImmutable $ended_at
 * @property ?WatchEnd $end_reason
 * @property ?CarbonImmutable $created_at
 */
#[Fillable([
    'account_id', 'user_id', 'tld_id', 'domain', 'stage', 'stage_since', 'doubted_stage', 'expires_at', 'free_from', 'premium', 'round',
    'looked_at', 'next_look_at', 'problem', 'ends_at', 'reminded_at', 'ended_at', 'end_reason',
])]
class NameWatch extends Model
{
    /** @use HasFactory<NameWatchFactory> */
    use HasFactory;

    /** @var array<string, mixed> */
    protected $attributes = [
        'stage' => 'new',
        'premium' => false,
        'round' => 1,
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'stage' => WatchStage::class,
            'stage_since' => 'immutable_datetime',
            'doubted_stage' => WatchStage::class,
            'expires_at' => 'immutable_datetime',
            'free_from' => 'immutable_datetime',
            'premium' => 'boolean',
            'round' => 'integer',
            'looked_at' => 'immutable_datetime',
            'next_look_at' => 'immutable_datetime',
            'ends_at' => 'immutable_datetime',
            'reminded_at' => 'immutable_datetime',
            'ended_at' => 'immutable_datetime',
            'end_reason' => WatchEnd::class,
            'created_at' => 'immutable_datetime',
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
     * Who asked.
     *
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<Tld, $this>
     */
    public function tld(): BelongsTo
    {
        return $this->belongsTo(Tld::class);
    }

    /**
     * The emails sent about it.
     *
     * @return HasMany<NameWatchNotice, $this>
     */
    public function notices(): HasMany
    {
        return $this->hasMany(NameWatchNotice::class);
    }

    /**
     * Who is written to: whoever asked, while they are still in the account, otherwise its first owner.
     */
    public function reader(): ?User
    {
        $account = $this->account()->first();
        $user = $this->user()->first();

        if ($account === null || $account->getAttribute('closed_at') !== null) {
            return null;
        }

        return $user !== null && ! $user->isClosed() && $user->roleIn($account) !== null ? $user : $account->firstOwner();
    }
}
