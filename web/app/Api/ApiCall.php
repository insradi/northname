<?php

namespace App\Api;

use App\Api\Spec\Endpoint;
use App\Enums\AccountRole;
use App\Enums\ApiErrorCode;
use App\Models\Account;
use App\Models\ApiToken;
use App\Models\Contact;
use App\Models\DnsZone;
use App\Models\Domain;
use App\Models\User;
use App\Support\Localization\LocaleFormat;
use Illuminate\Http\Request;

/**
 * One call of the customer API (P74): who makes it, in which account, and what was sent, already checked against the endpoint's
 * description. Whatever a call names is looked for in the token's own account and nowhere else, so what other accounts have
 * can't be probed.
 */
final class ApiCall
{
    /**
     * @param  array<string, mixed>  $query
     * @param  array<string, mixed>  $input
     */
    public function __construct(
        public readonly Endpoint $endpoint,
        public readonly ApiToken $token,
        public readonly User $user,
        public readonly Account $account,
        public readonly AccountRole $role,
        public array $query = [],
        public array $input = [],
    ) {}

    /**
     * The call being answered; null anywhere else, such as in a page or a queued job.
     */
    public static function current(?Request $request = null): ?self
    {
        $call = ($request ?? request())->attributes->get(self::class);

        return $call instanceof self ? $call : null;
    }

    /**
     * @param  ?string  $field  Where in the body it was named; null for one in the address
     */
    public function domain(string $name, ?string $field = null): Domain
    {
        $ascii = LocaleFormat::domainToAscii($name);
        $domain = $ascii === null ? null : $this->account->domains()->where('name', $ascii)->first();
        $problem = 'There is no such domain in this account.';

        return $domain ?? throw ($field === null ? new ApiProblem(ApiErrorCode::NotFound, $problem) : ApiProblem::invalid([$field => [$problem]]));
    }

    public function zone(string $name): DnsZone
    {
        $zone = $this->domain($name)->dnsZone()->first();

        return $zone ?? throw new ApiProblem(ApiErrorCode::NotFound, 'This domain has no DNS zone here.');
    }

    /**
     * One of the account's own holders, as it may choose for new domains.
     */
    public function contact(int $id, string $field = 'contact_id'): Contact
    {
        return $this->account->contacts()->own()->whereKey($id)->first()
            ?? throw ApiProblem::invalid([$field => ['There is no such contact in this account.']]);
    }

    /**
     * Spending money and renewing are for owners and billing members, as in the client area.
     */
    public function mustManageMoney(): void
    {
        if (! $this->role->managesMoney()) {
            throw new ApiProblem(ApiErrorCode::RoleForbidden, 'Only the account’s owners and billing members can do this.');
        }
    }

    public function text(string $field): string
    {
        $value = $this->input[$field] ?? null;

        return is_string($value) ? $value : '';
    }

    public function whole(string $field, int $otherwise = 0): int
    {
        $value = $this->input[$field] ?? null;

        return is_int($value) ? $value : $otherwise;
    }

    public function flag(string $field): bool
    {
        return ($this->input[$field] ?? null) === true;
    }

    /**
     * @return list<mixed>
     */
    public function many(string $field): array
    {
        $value = $this->input[$field] ?? null;

        return is_array($value) ? array_values($value) : [];
    }

    /**
     * @return list<string>
     */
    public function texts(string $field): array
    {
        return array_values(array_filter($this->many($field), is_string(...)));
    }
}
