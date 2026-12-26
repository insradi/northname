<?php

namespace App\Support;

use App\Api\ApiCall;
use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Support\Str;

class Audit
{
    /**
     * Record a security event. Context must never contain passwords, tokens or secrets. A staff member's role at the
     * time goes with it (P55), and the name of the API token when a program did it (P74).
     *
     * @param  array<string, mixed>  $context
     */
    public static function record(string $event, ?User $user = null, array $context = [], ?int $accountId = null): AuditLog
    {
        $request = request();
        $call = ApiCall::current($request);

        if ($call !== null) {
            $context += ['api_token' => $call->token->name];
        }

        return AuditLog::create([
            'event' => $event,
            'user_id' => $user?->getKey(),
            'actor_role' => $user === null ? null : StaffAccess::role($user)?->value,
            'account_id' => $accountId,
            'ip' => $request->ip(),
            'user_agent' => Str::limit((string) $request->userAgent(), 250, ''),
            'context' => $context === [] ? null : $context,
        ]);
    }
}
