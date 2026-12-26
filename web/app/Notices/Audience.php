<?php

namespace App\Notices;

use App\Enums\AccountRole;
use App\Enums\CustomerNoticeAudience;
use App\Enums\DomainContactRole;
use App\Enums\DomainStatus;
use App\Models\Account;
use App\Models\CustomerNotice;
use App\Models\Domain;
use App\Models\User;
use App\Privacy\HolderUse;
use App\Support\Localization\Locales;
use Illuminate\Database\Eloquent\Builder;

/**
 * Whose accounts a notice goes to, and who in them (P56).
 *
 * In an account it is the owners, for an incident also those who look after its technical side. When a shop closes down, it can
 * also be holders of its domains whose address nobody in the account has. An address nobody has confirmed gets nothing while its
 * account is empty: anybody can sign up with somebody else's.
 */
final class Audience
{
    /**
     * Every account it is meant for, whether or not anybody in it can be written to.
     *
     * @return Builder<Account>
     */
    public static function accounts(CustomerNotice $notice): Builder
    {
        $accounts = Account::query()->whereNull('accounts.closed_at')->whereNull('accounts.anonymised_at');

        return match ($notice->audience) {
            CustomerNoticeAudience::Everybody => $accounts,
            CustomerNoticeAudience::Site => $accounts->whereRaw('1 = 0'),
            default => $accounts->whereHas('domains', fn (Builder $domains) => self::meant($domains, $notice)),
        };
    }

    /**
     * Those of them that haven't been told yet and where somebody can be written to.
     *
     * @return Builder<Account>
     */
    public static function waiting(CustomerNotice $notice): Builder
    {
        return self::reachable(self::accounts($notice), $notice)
            ->whereNotIn('accounts.id', $notice->deliveries()->select('account_id'));
    }

    /**
     * Customers' accounts where nobody can be written to: they have to be told in another way.
     *
     * @return Builder<Account>
     */
    public static function unreachable(CustomerNotice $notice): Builder
    {
        return self::accounts($notice)
            // An account that has never had anything isn't a customer's yet.
            ->where(fn (Builder $account) => $account->whereHas('domains')->orWhereHas('orders'))
            ->whereNotIn('accounts.id', self::reachable(self::accounts($notice), $notice)->select('accounts.id'))
            ->whereNotIn('accounts.id', $notice->deliveries()->select('account_id'));
    }

    /**
     * The mailboxes in one account that hear of it, each once.
     *
     * @return list<array{user: ?User, email: string, locale: string}>
     */
    public static function in(Account $account, CustomerNotice $notice): array
    {
        $people = [];
        $members = $account->users()->orderBy('users.id')->get();
        $hasSomething = $account->domains()->exists() || $account->orders()->exists();

        foreach ($members as $member) {
            $told = in_array($member->roleIn($account), $notice->kind->roles(), true)
                && ! $member->is_staff && ! $member->isClosed()
                && ($member->hasVerifiedEmail() || $hasSomething);

            if ($told) {
                $email = mb_strtolower($member->email);
                $people[$email] = ['user' => $member, 'email' => $email, 'locale' => $member->preferredLocale()];
            }
        }

        if ($notice->tell_holders) {
            $known = $members->map(fn (User $member): string => mb_strtolower($member->email))->all();
            // Contacts have no language of their own (P42).
            $locale = $account->firstOwner()?->preferredLocale() ?? Locales::default();

            foreach (self::held($account, $notice) as $email => $domains) {
                if (! in_array($email, $known, true)) {
                    $people[$email] = ['user' => null, 'email' => $email, 'locale' => $locale];
                }
            }
        }

        return array_values($people);
    }

    /**
     * The account's domains it is about, by the address of their holder.
     *
     * @return array<string, list<string>>
     */
    public static function held(Account $account, CustomerNotice $notice): array
    {
        $held = [];
        $domains = self::meant($account->domains()->getQuery(), $notice)
            ->with(['contacts' => fn ($contacts) => $contacts->wherePivot('role', DomainContactRole::Registrant->value)])
            ->orderBy('domains.name')
            ->get();

        foreach ($domains as $domain) {
            $email = mb_strtolower(trim((string) $domain->contacts->first()?->email));

            if ($email !== '') {
                $held[$email][] = $domain->name;
            }
        }

        return $held;
    }

    /**
     * Domains that are still here, and only some of them when it is about certain registries or names.
     *
     * @param  Builder<Domain>  $domains
     * @return Builder<Domain>
     */
    private static function meant(Builder $domains, CustomerNotice $notice): Builder
    {
        $domains->whereIn('domains.status', array_map(fn (DomainStatus $status): string => $status->value, HolderUse::LIVE));

        return match ($notice->audience) {
            CustomerNoticeAudience::Registries => $domains->whereHas('tld', fn (Builder $tld) => $tld->whereIn('backend', $notice->registries ?? [])),
            CustomerNoticeAudience::Listed => $domains->whereIn('domains.name', $notice->domains ?? []),
            default => $domains,
        };
    }

    /**
     * What in() asks of each account, asked of the database.
     *
     * @param  Builder<Account>  $accounts
     * @return Builder<Account>
     */
    private static function reachable(Builder $accounts, CustomerNotice $notice): Builder
    {
        $roles = array_map(fn (AccountRole $role): string => $role->value, $notice->kind->roles());
        $member = fn (Builder $user) => $user->whereIn('account_user.role', $roles)->where('users.is_staff', false)->whereNull('users.closed_at');

        return $accounts->where(function (Builder $account) use ($member, $notice): void {
            $account
                ->whereHas('users', fn (Builder $user) => $member($user)->whereNotNull('users.email_verified_at'))
                ->orWhere(fn (Builder $customer) => $customer
                    ->whereHas('users', $member)
                    ->where(fn (Builder $something) => $something->whereHas('domains')->orWhereHas('orders')));

            if ($notice->tell_holders) {
                $account->orWhereHas('domains', fn (Builder $domains) => self::meant($domains, $notice)
                    ->whereHas('contacts', fn (Builder $contact) => $contact
                        ->where('domain_contacts.role', DomainContactRole::Registrant->value)
                        ->where('contacts.email', '!=', '')
                        // Somebody in the account who isn't told by their role isn't told as a holder either.
                        ->whereNotExists(fn ($known) => $known->from('users')
                            ->join('account_user', 'account_user.user_id', '=', 'users.id')
                            ->whereColumn('account_user.account_id', 'domains.account_id')
                            ->whereColumn('users.email', 'contacts.email'))));
            }
        });
    }
}
