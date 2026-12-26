<?php

namespace App\Api\Tokens;

use App\ClientArea\ClientAreaProblem;
use App\ClientArea\IdentityCheck;
use App\Enums\AccountRole;
use App\Enums\ApiErrorCode;
use App\Enums\ApiScope;
use App\Models\Account;
use App\Models\ApiToken;
use App\Models\User;
use App\Security\SecurityAlerts;
use App\Support\Audit;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\NewAccessToken;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * Tokens of the customer API (P74). A member makes one for an account, with their password (and authenticator code), for things
 * their own role allows. It is shown once and only its hash is kept. Owners see and revoke every token of the account, others
 * their own; the owners hear by email of each one made and revoked.
 */
class ApiTokens
{
    public function __construct(
        private readonly IdentityCheck $identity,
        private readonly SecurityAlerts $alerts,
    ) {}

    /**
     * @return Collection<int, ApiToken>
     */
    public static function visibleTo(User $user, Account $account): Collection
    {
        return ApiToken::query()
            ->where('account_id', $account->id)
            ->when($user->roleIn($account) !== AccountRole::Owner, fn ($query) => $query->whereMorphedTo('tokenable', $user))
            ->with('user')
            ->latest('id')
            ->get();
    }

    /**
     * What a member with this role can choose from.
     *
     * @return list<ApiScope>
     */
    public static function scopesFor(AccountRole $role): array
    {
        return array_values(array_filter(ApiScope::cases(), fn (ApiScope $scope): bool => $scope->allowedTo($role)));
    }

    /**
     * @param  list<ApiScope>  $scopes
     * @param  list<string>  $addresses  Where it may be used from; none for anywhere
     *
     * @throws ClientAreaProblem
     */
    public function create(Account $account, User $user, string $name, array $scopes, ?CarbonInterface $expiresAt, array $addresses, #[\SensitiveParameter] string $password, ?string $code): NewAccessToken
    {
        $role = $user->roleIn($account);

        if ($role === null || $scopes === [] || array_diff(array_column($scopes, 'value'), array_column(self::scopesFor($role), 'value')) !== []) {
            throw new ClientAreaProblem(__('Choose at least one thing the token may do.'), ApiErrorCode::Refused);
        }

        if (ApiToken::query()->where('account_id', $account->id)->count() >= config()->integer('northname.api.tokens_per_account')) {
            throw new ClientAreaProblem(__('This account has as many tokens as it can have. Revoke one you no longer need first.'), ApiErrorCode::Refused);
        }

        $this->identity->verify($user, $password, $code);

        return DB::transaction(function () use ($account, $user, $name, $scopes, $expiresAt, $addresses): NewAccessToken {
            $secret = $user->generateTokenString();
            $token = $user->tokens()->create([
                'account_id' => $account->id,
                'name' => $name,
                'token' => hash('sha256', $secret),
                'abilities' => array_column($scopes, 'value'),
                'allowed_ips' => $addresses === [] ? null : $addresses,
                'expires_at' => $expiresAt,
            ]);

            Audit::record('api_token.created', $user, [
                'token' => $token->id,
                'name' => $name,
                'scopes' => $token->abilities,
                'expires_at' => $expiresAt?->toIso8601String(),
                'addresses' => $addresses,
            ], $account->id);
            $this->alerts->apiToken(SecurityAlerts::API_TOKEN_CREATED, $token, $user, request()->ip());

            return new NewAccessToken($token, $token->id.'|'.$secret);
        });
    }

    /**
     * Gone at once: the next call with it is refused.
     *
     * @throws ClientAreaProblem
     */
    public function revoke(ApiToken $token, User $by): void
    {
        $account = $token->account()->firstOrFail();

        if ($token->tokenable_id !== $by->id && $by->roleIn($account) !== AccountRole::Owner) {
            throw new ClientAreaProblem(__('Only the account’s owners can revoke somebody else’s token.'));
        }

        DB::transaction(function () use ($token, $by, $account): void {
            Audit::record('api_token.revoked', $by, ['token' => $token->id, 'name' => $token->name, 'of' => $token->tokenable_id], $account->id);
            $this->alerts->apiToken(SecurityAlerts::API_TOKEN_REVOKED, $token, $by, null);
            $token->delete();
        });
    }

    /**
     * Staff stop one that harms the service or has fallen into the wrong hands. The owners hear that it was us.
     */
    public function revokeByStaff(ApiToken $token, User $staff, string $reason): void
    {
        DB::transaction(function () use ($token, $staff, $reason): void {
            Audit::record('api_token.revoked', $staff, ['token' => $token->id, 'name' => $token->name, 'of' => $token->tokenable_id, 'reason' => $reason], $token->account_id);
            $this->alerts->apiToken(SecurityAlerts::API_TOKEN_REVOKED, $token, null, null);
            $token->delete();
        });
    }

    /**
     * Someone who leaves an account takes their tokens for it with them.
     */
    public static function forget(int $userId, ?int $accountId = null): void
    {
        ApiToken::query()
            ->where('tokenable_type', (new User)->getMorphClass())
            ->where('tokenable_id', $userId)
            ->when($accountId !== null, fn ($query) => $query->where('account_id', $accountId))
            ->delete();
    }

    /**
     * Addresses and networks as somebody types them, one a line: 203.0.113.7, 203.0.113.0/24, 2001:db8::/48.
     *
     * @return list<string>
     *
     * @throws ClientAreaProblem
     */
    public static function addresses(string $typed): array
    {
        $addresses = array_values(array_unique(array_filter(preg_split('/[\s,;]+/', $typed) ?: [], fn (string $part): bool => $part !== '')));
        $most = config()->integer('northname.api.addresses_per_token');

        foreach ($addresses as $address) {
            [$ip, $bits] = [...explode('/', $address, 2), null];
            $isAddress = filter_var($ip, FILTER_VALIDATE_IP) !== false;
            $longest = str_contains((string) $ip, ':') ? 128 : 32;

            if (! $isAddress || ($bits !== null && (preg_match('/^\d{1,3}$/', $bits) !== 1 || (int) $bits < 1 || (int) $bits > $longest)) || ! IpUtils::checkIp((string) $ip, $address)) {
                throw new ClientAreaProblem(__(':address is not an IP address or network. Write one a line, such as 203.0.113.7 or 203.0.113.0/24.', ['address' => $address]));
            }
        }

        if (count($addresses) > $most) {
            throw new ClientAreaProblem(__('A token can have at most :count addresses.', ['count' => $most]));
        }

        return $addresses;
    }
}
