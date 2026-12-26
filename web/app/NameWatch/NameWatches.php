<?php

namespace App\NameWatch;

use App\ClientArea\ClientAreaProblem;
use App\Jobs\LookAtWatchedNames;
use App\Models\Account;
use App\Models\NameWatch;
use App\Models\Tld;
use App\Models\User;
use App\Privacy\HolderUse;
use App\Settings\Groups\RegistrySettings;
use App\Storefront\DomainSearchService;
use App\Support\Localization\LocaleFormat;
use BackedEnum;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;

/**
 * What customers do with watched names (P65): have us watch one that somebody else has, stop, or go on for another year.
 * Everybody in the account may; whoever asked gets the emails. Nothing is recorded in the security log, because the names
 * somebody would like to have are nobody's business once the watch is over (Rules\EndedWatches).
 */
class NameWatches
{
    public function __construct(
        private readonly RegistrySettings $settings,
        private readonly DomainSearchService $search,
    ) {}

    /**
     * How many names an account may watch at a time.
     */
    public function limit(): int
    {
        return $this->settings->watchedNamesPerAccount();
    }

    /**
     * The names the account watches now, as the search shows them.
     *
     * @return list<string>
     */
    public function names(Account $account): array
    {
        $names = [];

        foreach ($account->nameWatches()->whereNull('ended_at')->orderBy('id')->get() as $watch) {
            $names[] = $watch->domain;
        }

        return $names;
    }

    /**
     * Starts watching a name. One that is watched already stays as it is; one whose watch has ended starts anew.
     *
     * @param  string  $typed  As the customer wrote it: a name with its ending, or its web address
     *
     * @throws ClientAreaProblem
     */
    public function add(Account $account, User $user, string $typed): NameWatch
    {
        [$name, $tld] = $this->read($typed);
        $domain = LocaleFormat::domain($name);

        if ($account->domains()->where('name', $name)->whereIn('status', self::live())->exists()) {
            throw new ClientAreaProblem(__(':domain is in your account already.', ['domain' => $domain]));
        }

        $limit = $this->limit();
        $watch = DB::transaction(function () use ($account, $user, $name, $tld, $limit): NameWatch {
            // The account's row is the lock: two requests at once can't both take the last place.
            Account::query()->lockForUpdate()->findOrFail($account->id);
            $known = $account->nameWatches()->where('domain', $name)->first();

            if ($known !== null && $known->ended_at === null) {
                return $known;
            }

            if ($account->nameWatches()->whereNull('ended_at')->count() >= $limit) {
                throw new ClientAreaProblem(trans_choice('You already watch :count name, the most an account can. Stop watching it first.|You already watch :count names, the most an account can. Stop watching one first.', $limit));
            }

            if (! RateLimiter::attempt('name-watch-adds:'.$account->id, config()->integer('northname.name_watch.adds_per_day'), fn (): bool => true, 86400)) {
                throw new ClientAreaProblem(__('That was a lot of names for one day. Go on tomorrow.'));
            }

            $known?->delete();

            return NameWatch::create([
                'account_id' => $account->id,
                'user_id' => $user->id,
                'tld_id' => $tld->id,
                'domain' => $name,
                'next_look_at' => now(),
                'ends_at' => self::end(),
            ]);
        });

        if ($watch->wasRecentlyCreated) {
            LookAtWatchedNames::dispatch()->afterCommit();
        }

        return $watch;
    }

    /**
     * Another year from today.
     */
    public function keep(NameWatch $watch): void
    {
        $watch->update(['ends_at' => self::end(), 'reminded_at' => null]);
    }

    public function stop(NameWatch $watch): void
    {
        $watch->delete();
    }

    /**
     * The states in which a domain is the account's own.
     *
     * @return list<string>
     */
    public static function live(): array
    {
        return array_map(fn (BackedEnum $status): string => (string) $status->value, HolderUse::LIVE);
    }

    private static function end(): CarbonImmutable
    {
        return CarbonImmutable::now()->addMonthsNoOverflow(config()->integer('northname.name_watch.months'));
    }

    /**
     * @return array{0: string, 1: Tld}
     *
     * @throws ClientAreaProblem
     */
    private function read(string $typed): array
    {
        [$label, $ending] = $this->search->parse($typed) ?? [null, null];
        $name = $label === null || $ending === null ? null : LocaleFormat::domainToAscii("{$label}.{$ending}");

        if ($name === null) {
            throw new ClientAreaProblem(__('Write the whole name with its ending, such as example.com.'));
        }

        // The catalogue has endings in ASCII too. Where no new names are given out, there is nothing to wait for.
        $tld = Tld::query()->where('name', explode('.', $name, 2)[1])->where(Tld::OPEN)->first();

        if ($tld === null) {
            throw new ClientAreaProblem(__('We don’t sell names that end in .:ending, so we can’t watch this one.', ['ending' => $ending]));
        }

        return [$name, $tld];
    }
}
