<?php

namespace App\Livewire\Storefront;

use App\Checkout\NewOrders;
use App\ClientArea\ClientAreaProblem;
use App\ClientArea\CurrentAccount;
use App\Enums\PriceAction;
use App\Models\Account;
use App\Models\Tld;
use App\Models\User;
use App\NameWatch\NameWatches;
use App\Pricing\PriceQuoter;
use App\Privacy\IpAddress;
use App\Storefront\CartManager;
use App\Storefront\DomainSearchService;
use App\Storefront\SearchOutcome;
use App\Storefront\SearchResult;
use App\Support\Localization\LocaleFormat;
use App\Support\Localization\Locales;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * The storefront search (P14, paged in P29).
 *
 * Northname offers every ending Dynadot sells, and Dynadot answers one name a second, so asking about all of them
 * at once would leave the customer looking at a spinner for minutes. Instead a page of endings appears straight
 * away, each one filling in as its answer arrives, and "More endings" asks for the next page. Whatever the
 * customer does, the registries are only ever asked through the shared queue, at their own pace.
 */
class DomainSearch extends Component
{
    #[Locked]
    public string $locale = 'en';

    public string $query = '';

    /** The name the results on screen belong to, so a half-typed new query doesn't mix with them. */
    #[Locked]
    public string $searched = '';

    /** The same name as the customer sees it, tidied up: "  Varattu " becomes "varattu". */
    #[Locked]
    public string $label = '';

    /** The name has å, ä or ö in it, so only the endings that take them are shown. */
    #[Locked]
    public bool $idn = false;

    /**
     * Locked, like everything here but the box people type in: these rows say which names are asked about, and what goes into the cart
     * at which ending's price, so a browser may not change them (P51).
     *
     * @var list<array{domain: string, label: string, tld: string, direct: bool, status: string, price_cents: int|null, renewal_cents: int|null}>
     */
    #[Locked]
    public array $results = [];

    #[Locked]
    public string $message = '';

    #[Locked]
    public bool $error = false;

    /** More endings can be asked for. */
    #[Locked]
    public bool $hasMore = false;

    #[Locked]
    public int $total = 0;

    /** The ending that was typed, when it gives out no new names (P73). */
    #[Locked]
    public string $over = '';

    /** How many times answers have been asked for, so a registry that never answers can't be polled for ever. */
    #[Locked]
    public int $polls = 0;

    /** @var list<string> */
    #[Locked]
    public array $inCart = [];

    /** @var list<string> The taken names this customer has us watch (P65) */
    #[Locked]
    public array $watching = [];

    /** What came of pressing "Watch". */
    #[Locked]
    public string $watchMessage = '';

    #[Locked]
    public bool $watchFailed = false;

    /**
     * @param  string  $query  Searched for at once, for a link that leads to a name
     */
    public function mount(?string $locale = null, string $query = ''): void
    {
        $this->locale = Locales::supportedOrNull($locale) ?? app()->getLocale();
        Locales::apply($this->locale);
        $this->message = Tld::query()->where('name', 'fi')->where(Tld::OPEN)->exists()
            ? __('.fi supports å, ä and ö. Try your company name.')
            : __('Write a name, with its ending or without.');
        $this->inCart = app(CartManager::class)->domains();
        $account = $this->account();
        $this->watching = $account === null ? [] : app(NameWatches::class)->names($account);
        $this->query = $query;

        if ($query !== '') {
            $this->search();
        }
    }

    public function hydrate(): void
    {
        Locales::apply($this->locale);
    }

    public function search(): void
    {
        if (! $this->withinRateLimit()) {
            return;
        }

        // Nothing waits on a registry here: the endings appear at once and their answers follow (P29). With seven
        // hundred endings and Dynadot answering one a second, asking first would mean seconds of blank page.
        $outcome = app(DomainSearchService::class)->search($this->query, ask: false);

        if ($outcome->status === SearchOutcome::INVALID) {
            $this->fail(__('Use letters, numbers and hyphens, 2 to 63 characters, without a hyphen at the start or end.'));

            return;
        }

        if ($outcome->status === SearchOutcome::NO_ENDINGS) {
            $this->fail(__('No domain endings are available right now.'));

            return;
        }

        $this->error = false;
        $this->watchMessage = '';
        $this->searched = $this->query;
        $this->label = $outcome->label;
        $this->idn = $outcome->idn;
        $this->polls = 0;
        $this->results = array_map(fn (SearchResult $result): array => $result->toArray(), $outcome->results);
        $this->hasMore = $outcome->hasMore;
        $this->total = $outcome->total;
        $this->over = $outcome->over;
        $this->describe();
    }

    /**
     * The next page of endings. They appear at once and their answers follow.
     */
    public function loadMore(): void
    {
        if (! $this->hasMore || $this->searched === '' || ! $this->withinRateLimit()) {
            return;
        }

        $outcome = app(DomainSearchService::class)->search($this->searched, count($this->results), ask: false);

        if ($outcome->status !== SearchOutcome::OK) {
            return;
        }

        $this->polls = 0;
        $this->results = [...$this->results, ...array_map(fn (SearchResult $result): array => $result->toArray(), $outcome->results)];
        $this->hasMore = $outcome->hasMore;
        $this->describe();
    }

    /**
     * Fills in the answers that had not arrived yet. The page calls this while anything is still being checked.
     */
    public function resolve(): void
    {
        $pending = $this->pending();

        if ($pending === []) {
            return;
        }

        $this->polls++;

        // A registry that has not answered after this many tries is not going to: those endings say "try later"
        // rather than spinning for ever.
        if ($this->polls > config()->integer('northname.storefront.search_max_polls')) {
            $this->giveUp($pending);

            return;
        }

        $resolved = app(DomainSearchService::class)->resolve($pending);

        if ($resolved === []) {
            return;
        }

        $this->results = array_map(function (array $row) use ($resolved): array {
            $result = $resolved[$row['domain']] ?? null;

            return $result === null ? $row : $result->toArray();
        }, $this->results);

        $this->describe();
    }

    /**
     * Add a domain from the results to the cart, or take it out again.
     */
    public function toggle(string $domain): void
    {
        $carts = app(CartManager::class);

        if (in_array($domain, $this->inCart, true)) {
            $carts->remove($domain);
        } else {
            $row = collect($this->results)->firstWhere('domain', $domain);

            if (! is_array($row) || $row['status'] !== SearchResult::AVAILABLE || ! NewOrders::open()) {
                return;
            }

            $tld = Tld::query()->where('name', $row['tld'])->where(Tld::OPEN)->first();
            $quote = $tld === null ? null : app(PriceQuoter::class)->quote($tld, PriceAction::Register, 1);
            // An ending with no renewal price isn't fully priced, so it is not sold at all (P72).
            $renewal = $tld === null ? null : app(PriceQuoter::class)->quote($tld, PriceAction::Renew, 1);

            if ($tld === null || $quote === null || $renewal === null) {
                return;
            }

            $carts->add($tld, $domain, $quote->priceCents);
        }

        $this->inCart = $carts->domains();
        $this->dispatch('cart-updated');
    }

    /**
     * Has us watch a taken name (P65), or no longer. Guests get a link to the page of watched names instead, which has them
     * sign in first. (Not called "watch": Livewire's script keeps that name for itself.)
     */
    public function watchName(string $domain): void
    {
        $row = collect($this->results)->firstWhere('domain', $domain);
        $account = $this->account();
        $user = auth()->user();

        if (! is_array($row) || $row['status'] !== SearchResult::TAKEN || $account === null || ! $user instanceof User) {
            return;
        }

        $watches = app(NameWatches::class);
        $name = ['domain' => LocaleFormat::domain($domain)];
        $watched = $account->nameWatches()->where('domain', $domain)->whereNull('ended_at')->first();
        $this->watchFailed = false;

        try {
            if ($watched !== null) {
                $watches->stop($watched);
                $this->watchMessage = __('We no longer watch :domain.', $name);
            } else {
                $watches->add($account, $user, $domain);
                $this->watchMessage = __('We are watching :domain, and write to you when it can be registered.', $name);
            }
        } catch (ClientAreaProblem $problem) {
            $this->watchFailed = true;
            $this->watchMessage = $problem->getMessage();
        }

        $this->watching = $watches->names($account);
    }

    /**
     * Whether the page should keep asking for answers.
     */
    public function isChecking(): bool
    {
        return $this->pending() !== [];
    }

    public function render(): View
    {
        $user = auth()->user();

        return view('livewire.storefront.domain-search', [
            // Worked out here rather than in the view: the page only keeps asking while something is still unanswered.
            'checking' => $this->isChecking(),
            // Staff have no client area to watch names in.
            'canWatch' => ! ($user instanceof User && $user->is_staff),
            'signedIn' => $this->account() !== null,
            'ordersOpen' => NewOrders::open(),
        ]);
    }

    /**
     * The account the visitor works in, once they have confirmed their email address: before that, they can't open the
     * client area either.
     */
    private function account(): ?Account
    {
        $user = auth()->user();

        return $user instanceof User && $user->hasVerifiedEmail() ? app(CurrentAccount::class)->for($user) : null;
    }

    /**
     * @return list<string>
     */
    private function pending(): array
    {
        return array_values(array_map(
            fn (array $row): string => $row['domain'],
            array_filter($this->results, fn (array $row): bool => $row['status'] === SearchResult::CHECKING),
        ));
    }

    /**
     * @param  list<string>  $pending
     */
    private function giveUp(array $pending): void
    {
        $this->results = array_map(function (array $row) use ($pending): array {
            if (in_array($row['domain'], $pending, true)) {
                $row['status'] = SearchResult::UNKNOWN;
            }

            return $row;
        }, $this->results);

        $this->describe();
    }

    /**
     * What the line above the results says, worked out from the results themselves so it is right after a search,
     * after "more endings" and after every round of answers.
     */
    private function describe(): void
    {
        $statuses = array_column($this->results, 'status');
        $checking = count(array_filter($statuses, fn (string $status): bool => $status === SearchResult::CHECKING));
        $unknown = count(array_filter($statuses, fn (string $status): bool => $status === SearchResult::UNKNOWN));
        $available = count(array_filter($statuses, fn (string $status): bool => $status === SearchResult::AVAILABLE));

        $this->message = match (true) {
            $checking > 0 => trans_choice('Checking :count more ending…|Checking :count more endings…', $checking, ['count' => $checking]),
            $unknown > 0 => __('Some endings could not be checked right now. Try again in a moment.'),
            $this->idn => __('Names with å, ä or ö are shown only for endings that support them.'),
            default => __(':available of :total endings available for “:name”.', [
                'available' => $available,
                'total' => count($this->results),
                'name' => $this->label,
            ]),
        };
    }

    private function withinRateLimit(): bool
    {
        $limiter = 'domain-search:'.IpAddress::subscriber((string) request()->ip());

        if (RateLimiter::tooManyAttempts($limiter, config()->integer('northname.storefront.searches_per_minute'))) {
            $this->fail(__('Too many searches. Please wait a minute.'));

            return false;
        }

        RateLimiter::hit($limiter, 60);

        return true;
    }

    private function fail(string $message): void
    {
        $this->error = true;
        $this->over = '';
        $this->results = [];
        $this->hasMore = false;
        $this->message = $message;
    }
}
