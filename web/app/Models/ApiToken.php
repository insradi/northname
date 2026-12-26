<?php

namespace App\Models;

use App\Enums\ApiScope;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * A token of the customer API (P74): made by a member for one account, with scopes, and gone the moment it is revoked. It
 * acts as that member, so it can never do more than they can (App\Api\Tokens\ApiTokens makes and revokes them).
 *
 * @property int $id
 * @property int $account_id
 * @property int $tokenable_id
 * @property string $name
 * @property list<string> $abilities
 * @property ?list<string> $allowed_ips
 * @property ?list<array{address: string, seen: string}> $addresses Where it was used from, and on which day last
 * @property ?Carbon $last_used_at
 * @property ?string $last_used_ip
 * @property ?Carbon $expires_at
 * @property ?Carbon $created_at
 */
class ApiToken extends PersonalAccessToken
{
    protected $table = 'api_tokens';

    /** @var array<int, string> */
    protected $fillable = ['account_id', 'name', 'token', 'abilities', 'allowed_ips', 'expires_at'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'allowed_ips' => 'array',
            'addresses' => 'array',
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
     * The member who made it.
     *
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'tokenable_id');
    }

    /**
     * @return list<ApiScope>
     */
    public function scopes(): array
    {
        return array_values(array_filter(array_map(ApiScope::tryFrom(...), $this->abilities)));
    }

    public function isExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }
}
