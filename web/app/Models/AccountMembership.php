<?php

namespace App\Models;

use App\Api\Tokens\ApiTokens;
use App\Enums\AccountRole;
use Illuminate\Database\Eloquent\Relations\Pivot;

/**
 * @property int $id
 * @property int $account_id
 * @property int $user_id
 * @property AccountRole $role
 */
class AccountMembership extends Pivot
{
    protected $table = 'account_user';

    public $incrementing = true;

    protected static function booted(): void
    {
        // Whoever leaves an account, or is removed, takes their API tokens for it with them (P74).
        static::deleted(fn (AccountMembership $membership) => ApiTokens::forget($membership->user_id, $membership->account_id));
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'role' => AccountRole::class,
        ];
    }
}
