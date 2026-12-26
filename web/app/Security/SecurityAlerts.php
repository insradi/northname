<?php

namespace App\Security;

use App\Enums\AccountRole;
use App\Models\Account;
use App\Models\ApiToken;
use App\Models\Domain;
use App\Models\TransferAwayRequest;
use App\Models\User;
use App\Notifications\SecurityAlert;
use App\Support\Audit;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/**
 * Hijack alerts (P49): every owner and technical member of the account gets an email when something happens that could
 * hand a domain or the account to someone else. Billing members are not told: they can't act on it.
 *
 * Alerts say what happened, when and, where known, who and from which address; they never carry a secret. Each one
 * is audited with the number of people told.
 */
class SecurityAlerts
{
    public const TRANSFER_CODE_SHOWN = 'transfer_code_shown';

    public const TRANSFER_AWAY_REQUESTED = 'transfer_away_requested';

    public const TRANSFER_AWAY_DENIED = 'transfer_away_denied';

    public const TRANSFERRED_AWAY = 'transferred_away';

    public const REGISTRANT_CHANGED = 'registrant_changed';

    public const NAMESERVERS_CHANGED = 'nameservers_changed';

    /** Of many domains at once (P66). */
    public const MANY_NAMESERVERS_CHANGED = 'many_nameservers_changed';

    public const TWO_FACTOR_DISABLED = 'two_factor_disabled';

    /** The customer API (P74). */
    public const API_TOKEN_CREATED = 'api_token_created';

    public const API_TOKEN_NEW_ADDRESS = 'api_token_new_address';

    public const API_TOKEN_REVOKED = 'api_token_revoked';

    public const WEBHOOK_ADDED = 'webhook_added';

    public const WEBHOOK_REMOVED = 'webhook_removed';

    /** How somebody signs in, and who works in an account (P51). */
    public const EMAIL_CHANGED = 'email_changed';

    public const PASSWORD_CHANGED = 'password_changed';

    public const MEMBER_ADDED = 'member_added';

    public const MEMBER_ROLE_CHANGED = 'member_role_changed';

    /** Where a domain's email goes (P51): that is where links for new passwords arrive. */
    public const MAIL_FORWARDED = 'mail_forwarded';

    public const MAIL_SERVERS_CHANGED = 'mail_servers_changed';

    /**
     * @param  ?string  $token  The API token that read it, if a program did (P74)
     */
    public function transferCodeShown(Domain $domain, User $by, ?string $ip, ?string $token = null): void
    {
        $this->forDomain($domain, self::TRANSFER_CODE_SHOWN, ['by' => $by->name, 'ip' => $ip, 'token' => $token]);
    }

    /**
     * A token of the customer API was made, used from somewhere new, or revoked (P74): for the account's owners, and whoever it
     * belongs to.
     *
     * @param  self::API_TOKEN_*  $kind
     * @param  ?User  $by  Null when staff revoke one
     */
    public function apiToken(string $kind, ApiToken $token, ?User $by, ?string $ip): void
    {
        $maker = $token->user()->first();
        $this->tellOwners($kind, $token->account()->firstOrFail(), $maker, [
            'token' => $token->name,
            'of' => $maker?->name,
            'by' => $by?->name,
            'ip' => $ip,
            'scopes' => $token->abilities,
        ]);
    }

    /**
     * Someone has the account tell another server what happens in it (P74).
     */
    public function webhookAdded(Account $account, User $by, string $host): void
    {
        $this->tellOwners(self::WEBHOOK_ADDED, $account, $by, ['by' => $by->name, 'host' => $host]);
    }

    /**
     * By staff: when a member removes one, nobody needs telling.
     */
    public function webhookRemoved(Account $account, string $host): void
    {
        $this->tellOwners(self::WEBHOOK_REMOVED, $account, null, ['host' => $host]);
    }

    /**
     * Somebody signs in with another email address from now on. The old one hears of it, because links for a new password no longer go
     * there, and so do the others who look after the same accounts.
     */
    public function emailChanged(User $user, string $before): void
    {
        $others = new Collection;

        foreach ($user->accounts()->get() as $account) {
            $others = $others->merge($this->recipients($account));
        }

        $others = $others->unique('id')->reject(fn (User $person): bool => $person->is($user))->values();
        $details = ['user' => $user->name, 'from' => $before, 'to' => $user->email, 'at' => now()->toIso8601String()];
        $locale = $user->preferredLocale();

        DB::afterCommit(function () use ($user, $others, $details, $before, $locale): void {
            Notification::route('mail', $before)->notify((new SecurityAlert(self::EMAIL_CHANGED, null, $details))->locale($locale));
            Notification::send($others, new SecurityAlert(self::EMAIL_CHANGED, null, $details));
            Audit::record('security.alert_sent', null, ['kind' => self::EMAIL_CHANGED, 'user' => $user->id, 'recipients' => $others->count() + 1]);
        });
    }

    /**
     * Whether they changed it or chose a new one with the link in our email: whoever's password it is hears of it.
     */
    public function passwordChanged(User $user, ?string $ip): void
    {
        $alert = new SecurityAlert(self::PASSWORD_CHANGED, null, ['ip' => $ip, 'at' => now()->toIso8601String()]);

        DB::afterCommit(function () use ($user, $alert): void {
            $user->notify($alert);
            Audit::record('security.alert_sent', null, ['kind' => self::PASSWORD_CHANGED, 'user' => $user->id, 'recipients' => 1]);
        });
    }

    /**
     * For the account's owners; whoever was added has an email of their own.
     */
    public function memberAdded(Account $account, User $by, User $member, AccountRole $role): void
    {
        $this->tellOwners(self::MEMBER_ADDED, $account, null, $this->member($by, $member, $role), $member);
    }

    /**
     * Only for a role that can do more than the one before.
     */
    public function memberRoleChanged(Account $account, User $by, User $member, AccountRole $role): void
    {
        $this->tellOwners(self::MEMBER_ROLE_CHANGED, $account, $member, $this->member($by, $member, $role));
    }

    /**
     * @return array<string, string>
     */
    private function member(User $by, User $member, AccountRole $role): array
    {
        return ['by' => (string) $by->name, 'name' => (string) $member->name, 'email' => (string) $member->email, 'role' => $role->value];
    }

    /**
     * Email to an address of the domain goes to mailboxes it didn't go to before.
     *
     * @param  list<string>  $mailboxes
     */
    public function mailForwarded(Domain $domain, string $address, array $mailboxes, User $by): void
    {
        $this->forDomain($domain, self::MAIL_FORWARDED, ['by' => $by->name, 'address' => $address, 'after' => $mailboxes]);
    }

    /**
     * @param  list<string>  $servers  Those the domain's email didn't go to before
     */
    public function mailServersChanged(Domain $domain, array $servers, ?User $by): void
    {
        $this->forDomain($domain, self::MAIL_SERVERS_CHANGED, ['by' => $by?->name, 'after' => $servers]);
    }

    /**
     * @param  array<string, mixed>  $details
     */
    private function tellOwners(string $kind, Account $account, ?User $also, array $details, ?User $except = null): void
    {
        $owners = $account->users()->wherePivot('role', AccountRole::Owner->value)->orderBy('users.id')->get();
        $recipients = $also === null || $also->roleIn($account) === null ? $owners : $owners->push($also)->unique('id')->values();
        $recipients = $except === null ? $recipients : $recipients->reject(fn (User $person): bool => $person->is($except))->values();
        $alert = new SecurityAlert($kind, null, $details + ['account' => $account->name, 'at' => now()->toIso8601String()]);

        DB::afterCommit(function () use ($recipients, $alert, $kind, $account): void {
            Notification::send($recipients, $alert);
            Audit::record('security.alert_sent', null, ['kind' => $kind, 'recipients' => $recipients->count()], $account->id);
        });
    }

    /**
     * With a deny link for each person, while the registry still lets it be denied.
     */
    public function transferAwayRequested(Domain $domain, TransferAwayRequest $request): void
    {
        $this->forDomain($domain, self::TRANSFER_AWAY_REQUESTED, [], $request);
    }

    public function transferAwayDenied(Domain $domain, ?User $by): void
    {
        $this->forDomain($domain, self::TRANSFER_AWAY_DENIED, ['by' => $by?->name]);
    }

    public function transferredAway(Domain $domain): void
    {
        $this->forDomain($domain, self::TRANSFERRED_AWAY);
    }

    /**
     * @param  'northname'|'registry'  $source  Made through Northname, or seen at the registry without us
     */
    public function registrantChanged(Domain $domain, string $source): void
    {
        $this->forDomain($domain, self::REGISTRANT_CHANGED, ['source' => $source]);
    }

    /**
     * @param  list<string>  $before
     * @param  list<string>  $after
     * @param  'northname'|'registry'  $source
     */
    public function nameserversChanged(Domain $domain, array $before, array $after, string $source): void
    {
        $this->forDomain($domain, self::NAMESERVERS_CHANGED, ['before' => $before, 'after' => $after, 'source' => $source]);
    }

    /**
     * Many domains get the same nameservers (P66): one alert as it starts, instead of one for each domain.
     *
     * @param  list<string>  $domains
     * @param  list<string>  $nameservers
     */
    public function manyNameserversChanged(Account $account, array $domains, array $nameservers, ?User $by): void
    {
        $recipients = $this->recipients($account);
        $alert = new SecurityAlert(self::MANY_NAMESERVERS_CHANGED, null, [
            'domains' => array_slice($domains, 0, 50),
            'count' => count($domains),
            'after' => $nameservers,
            'by' => $by?->name,
            'at' => now()->toIso8601String(),
        ]);

        DB::afterCommit(function () use ($recipients, $alert, $domains, $account): void {
            Notification::send($recipients, $alert);
            Audit::record('security.alert_sent', null, ['kind' => self::MANY_NAMESERVERS_CHANGED, 'domains' => count($domains), 'recipients' => $recipients->count()], $account->id);
        });
    }

    /**
     * The user and everyone who looks after the accounts they are in: a second factor turned off is the first thing
     * someone who has taken over a sign-in does.
     */
    public function twoFactorDisabled(User $user, bool $byStaff): void
    {
        $recipients = new Collection([$user]);

        foreach ($user->accounts()->get() as $account) {
            $recipients = $recipients->merge($this->recipients($account));
        }

        $recipients = $recipients->unique('id')->values();
        $alert = new SecurityAlert(self::TWO_FACTOR_DISABLED, null, [
            'user' => $user->name,
            'email' => $user->email,
            'by_staff' => $byStaff,
            'at' => now()->toIso8601String(),
        ]);

        DB::afterCommit(function () use ($recipients, $alert, $user): void {
            Notification::send($recipients, $alert);
            Audit::record('security.alert_sent', null, ['kind' => self::TWO_FACTOR_DISABLED, 'user' => $user->id, 'recipients' => $recipients->count()]);
        });
    }

    /**
     * Owners and technical members: the people who can do something about a domain's security.
     *
     * @return Collection<int, User>
     */
    public function recipients(Account $account): Collection
    {
        return $account->users()
            ->wherePivotIn('role', [AccountRole::Owner->value, AccountRole::Technical->value])
            ->orderBy('users.id')
            ->get();
    }

    /**
     * @param  array<string, mixed>  $details
     */
    private function forDomain(Domain $domain, string $kind, array $details = [], ?TransferAwayRequest $request = null): void
    {
        $account = $domain->account()->first();

        if ($account === null) {
            return;
        }

        $recipients = $this->recipients($account);
        $alert = new SecurityAlert($kind, $domain->name, $details + ['at' => now()->toIso8601String()], $request?->uuid);

        // After the commit: a queued email must find what it talks about (the deny link looks up the request).
        DB::afterCommit(function () use ($recipients, $alert, $kind, $domain, $account): void {
            if ($recipients->isNotEmpty()) {
                Notification::send($recipients, $alert);
            }

            Audit::record('security.alert_sent', null, [
                'kind' => $kind,
                'domain' => $domain->name,
                'recipients' => $recipients->count(),
            ], $account->id);
        });
    }
}
