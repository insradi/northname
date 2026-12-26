<?php

namespace App\Http\Controllers;

use App\Api\Tokens\ApiTokens;
use App\ClientArea\ClientAreaProblem;
use App\Enums\AccountRole;
use App\Enums\ApiScope;
use App\Enums\WebhookEventType;
use App\Http\Controllers\Concerns\UsesCurrentAccount;
use App\Models\ApiToken;
use App\Support\Localization\LocaleFormat;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Account → API (P74): the tokens a customer's own programs work with (App\Api\Tokens\ApiTokens), and the webhooks that tell
 * their server what happens (AccountWebhookController).
 */
class AccountApiController
{
    use UsesCurrentAccount;

    public function show(Request $request): View
    {
        $account = $this->currentAccount($request);
        $user = $this->customer($request);
        $role = $user->roleIn($account);

        return view('account.api', [
            'account' => $account,
            'user' => $user,
            'isOwner' => $role === AccountRole::Owner,
            'tokens' => ApiTokens::visibleTo($user, $account),
            'scopes' => $role === null ? [] : ApiTokens::scopesFor($role),
            'webhooks' => $account->webhooks()->orderBy('id')->get(),
            'canManageWebhooks' => $role?->managesDomains() === true,
            'events' => WebhookEventType::choices(),
        ]);
    }

    /**
     * The new token is shown on the page that answers the form, and nowhere else: not in the session, not in a redirect, and not
     * in anybody's cache.
     */
    public function store(Request $request, ApiTokens $tokens): Response
    {
        $account = $this->currentAccount($request);
        $data = $request->validateWithBag('apiToken', [
            // Loading that page again sends the form again, which must not make a second token.
            'name' => ['required', 'string', 'max:100', Rule::unique('api_tokens')->where('account_id', $account->id)],
            'scopes' => ['required', 'array'],
            'scopes.*' => [Rule::enum(ApiScope::class)],
            'expires_on' => ['nullable', 'date_format:Y-m-d', 'after:today'],
            'addresses' => ['nullable', 'string', 'max:2000'],
            'password' => ['required', 'string'],
            'code' => ['nullable', 'string', 'max:20'],
        ], [
            'scopes.required' => __('Choose at least one thing the token may do.'),
            'name.unique' => __('There is a token with this name already.'),
        ], [
            'name' => __('Name'),
            'expires_on' => __('Last day'),
            'addresses' => __('Addresses'),
            'password' => __('Your password'),
            'code' => __('Authenticator code'),
        ]);

        try {
            $addresses = ApiTokens::addresses((string) ($data['addresses'] ?? ''));
        } catch (ClientAreaProblem $problem) {
            throw ValidationException::withMessages(['addresses' => $problem->getMessage()])->errorBag('apiToken');
        }

        $scopes = array_map(fn (mixed $scope): ApiScope => ApiScope::from((string) $scope), array_values(array_unique((array) $data['scopes'])));
        $expires = isset($data['expires_on']) ? CarbonImmutable::parse((string) $data['expires_on'])->endOfDay() : null;

        try {
            $made = $tokens->create($account, $this->customer($request), trim((string) $data['name']), $scopes, $expires, $addresses, (string) $data['password'], isset($data['code']) ? (string) $data['code'] : null);
        } catch (ClientAreaProblem $problem) {
            // Only who they are has no reason of its own.
            throw ValidationException::withMessages([$problem->reason === null ? 'password' : 'name' => $problem->getMessage()])->errorBag('apiToken');
        }

        return response()
            ->view('account.api-token', ['token' => $made->accessToken, 'secret' => $made->plainTextToken])
            ->header('Cache-Control', 'no-store, private');
    }

    public function destroy(Request $request, int $token, ApiTokens $tokens): RedirectResponse
    {
        // Another account's token isn't found at all.
        $found = ApiToken::query()->where('account_id', $this->currentAccount($request)->id)->findOrFail($token);

        try {
            $tokens->revoke($found, $this->customer($request));
        } catch (ClientAreaProblem $problem) {
            throw ValidationException::withMessages(['token' => $problem->getMessage()])->errorBag('apiTokenRevoke');
        }

        return redirect()->route('account.api')->with('status', __('The token “:name” is revoked. Programs that still have it are turned away.', ['name' => $found->name]));
    }

    /**
     * Where and when a token was last used, in the reader's language.
     */
    public static function lastUse(ApiToken $token): string
    {
        return $token->last_used_at === null
            ? __('Not used yet')
            : __('Last used on :date from :ip', ['date' => LocaleFormat::dateTime($token->last_used_at), 'ip' => (string) $token->last_used_ip]);
    }
}
