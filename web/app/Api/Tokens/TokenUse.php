<?php

namespace App\Api\Tokens;

use App\Models\Account;
use App\Models\ApiToken;
use App\Models\User;
use App\Security\SecurityAlerts;
use App\Support\Audit;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * When a token of the customer API was used, and from where (P74). The first call from an address it hasn't been used from
 * before goes into the security log, and the account's owners hear of it: a token that has leaked shows itself that way. Not
 * from addresses the token was given on purpose, and not without end.
 */
class TokenUse
{
    public function __construct(private readonly SecurityAlerts $alerts) {}

    public static function isAllowed(ApiToken $token, string $ip): bool
    {
        return $token->allowed_ips === null || IpUtils::checkIp($ip, $token->allowed_ips);
    }

    public function note(ApiToken $token, User $user, Account $account, string $ip): void
    {
        $place = self::place($ip);
        $today = now()->toDateString();
        $known = array_column($token->addresses ?? [], 'seen', 'address');
        $isNew = ! isset($known[$place]);

        // Two first calls at the same moment are one: whoever is quicker tells.
        if ($isNew && Cache::add("api-token-place:{$token->id}:{$place}", true, 3600)) {
            Audit::record('api_token.new_address', $user, ['token' => $token->id, 'name' => $token->name], $account->id);

            if ($token->allowed_ips === null && $this->mayTell($token)) {
                $this->alerts->apiToken(SecurityAlerts::API_TOKEN_NEW_ADDRESS, $token, null, $ip);
            }
        }

        if ($isNew || $known[$place] !== $today) {
            $known = array_slice([$place => $today] + $known, 0, config()->integer('northname.api.known_addresses'), true);
            $token->setAttribute('addresses', array_map(fn (string $address, string $seen): array => ['address' => $address, 'seen' => $seen], array_keys($known), $known));
        }

        // Once a minute is close enough, and a busy token doesn't write to the database with every call.
        if ($token->isDirty() || $token->last_used_ip !== $ip || $token->last_used_at === null || $token->last_used_at->lt(now()->subMinute())) {
            $token->forceFill(['last_used_at' => now(), 'last_used_ip' => $ip])->save();
        }
    }

    /**
     * What counts as one place: an IPv4 address, or the network an IPv6 address is in, whose last half changes by itself.
     */
    public static function place(string $ip): string
    {
        $packed = filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false ? false : inet_pton($ip);

        return $packed === false ? $ip : inet_ntop(substr($packed, 0, 8).str_repeat("\0", 8)).'/64';
    }

    /**
     * Drops the places a token hasn't been used from since then (P57).
     */
    public static function forgetAddresses(CarbonInterface $before): int
    {
        $changed = 0;

        ApiToken::query()->whereNotNull('addresses')->where('created_at', '<', $before)->chunkById(500, function (Collection $tokens) use ($before, &$changed): void {
            foreach ($tokens as $token) {
                $kept = array_values(array_filter($token->addresses ?? [], fn (array $place): bool => $place['seen'] >= $before->toDateString()));

                if ($kept !== $token->addresses) {
                    $token->setAttribute('addresses', $kept === [] ? null : $kept)->save();
                    $changed++;
                }
            }
        });

        return $changed;
    }

    private function mayTell(ApiToken $token): bool
    {
        $key = "api-token-alerts:{$token->id}:".now()->toDateString();
        Cache::add($key, 0, now()->addDay());

        return Cache::increment($key) <= config()->integer('northname.api.address_alerts_per_day');
    }
}
