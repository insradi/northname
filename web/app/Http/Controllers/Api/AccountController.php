<?php

namespace App\Http\Controllers\Api;

use App\Api\ApiCall;
use App\Api\Reply;
use App\Api\Resources\Moment;
use Illuminate\Http\JsonResponse;

/**
 * Who am I (P74): the account a token works in, and what it may do.
 */
class AccountController
{
    public function show(ApiCall $call): JsonResponse
    {
        return Reply::with([
            'name' => $call->account->name,
            'frozen' => $call->account->isFrozen(),
            'change_delay' => $call->account->delaysChanges(),
            'role' => $call->role->value,
            'token' => [
                'name' => $call->token->name,
                'scopes' => $call->token->abilities,
                'expires_at' => Moment::of($call->token->expires_at),
                'allowed_addresses' => $call->token->allowed_ips,
            ],
        ]);
    }
}
