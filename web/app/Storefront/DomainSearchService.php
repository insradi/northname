<?php

namespace App\Storefront;

use App\Enums\PriceAction;
use App\Enums\RegistryBackend as BackendName;
use App\Models\Tld;
use App\Pricing\PriceQuoter;
use App\Registry\BackendManager;
use App\Registry\RegistryError;
use App\Support\Localization\LocaleFormat;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * The storefront search: one name, checked against every ending that has new names, in bulk per registry backend. This is the
 * only synchronous registry call in the app (all others are queued operations), so results are cached briefly and the
 * Livewire component rate-limits it.
 */
class DomainSearchService
{
    public function __construct(
        private readonly BackendManager $backends,
        private readonly PriceQuoter $prices,
    ) {}

    /**
     * One page of endings for a name (P29).
     *
     * With hundreds of endings in the catalogue and Dynadot answering one name a second, checking everything at
     * once would take minutes. So a page is built, whatever can be answered inside the backend's own time budget
     * is answered, and the rest come back as `checking` for the caller to ask about again.
     *
     * @param  int  $offset  How many endings have already been shown
     * @param  int|null  $limit  Endings on this page; the configured page size by default
     * @param  bool  $ask  Ask the registries now. False answers from the cache alone, so the page can be shown at
     *                     once and the answers filled in by `resolve()` — which is what the storefront does.
     */
    public function search(string $query, int $offset = 0, ?int $limit = null, bool $ask = true): SearchOutcome
    {
        $parsed = $this->parse($query);

        if ($parsed === null) {
            return new SearchOutcome(SearchOutcome::INVALID);
        }

        [$label, $preferred] = $parsed;
        $idn = preg_match('/[^a-z0-9-]/', $label) === 1;
        $limit ??= config()->integer('northname.storefront.search_page_size');

        /** @var list<array{0: Tld, 1: string}> $all */
        $all = [];
        $endings = $this->orderedTlds($preferred);
        $over = $preferred !== null && Tld::query()->where(['name' => $preferred, 'is_active' => true, 'new_registrations' => false])->exists() ? $preferred : '';

        foreach ($endings as $tld) {
            if ($idn && ! $this->allowsIdn($tld, $label)) {
                continue;
            }

            $ascii = LocaleFormat::domainToAscii($label.'.'.$tld->name);

            if ($ascii !== null) {
                $all[] = [$tld, $ascii];
            }
        }

        if ($all === []) {
            // A shop that sells nothing yet has nothing against the name.
            return new SearchOutcome($idn || $endings->isEmpty() ? SearchOutcome::NO_ENDINGS : SearchOutcome::INVALID, $label, $idn);
        }

        $total = count($all);
        $candidates = array_slice($all, max(0, $offset), max(1, $limit));

        if ($candidates === []) {
            return new SearchOutcome(SearchOutcome::OK, $label, $idn, [], false, false, $total);
        }

        [$statuses, $refused] = $this->availability($candidates, $ask);
        $results = [];

        foreach ($candidates as [$tld, $ascii]) {
            // Not answered yet is not the same as "the registry said no": one keeps asking, the other gives up.
            $status = $statuses[$ascii] ?? (in_array($tld->backend->value, $refused, true) ? SearchResult::UNKNOWN : SearchResult::CHECKING);
            $results[] = $this->result($tld, $ascii, $status);
        }

        return new SearchOutcome(
            status: SearchOutcome::OK,
            label: $label,
            idn: $idn,
            results: $results,
            unchecked: array_filter($results, fn (SearchResult $r): bool => $r->status === SearchResult::UNKNOWN) !== [],
            hasMore: $offset + count($candidates) < $total,
            total: $total,
            over: $over,
        );
    }

    /**
     * A whole name as somebody asks for it (P74), in ASCII, with the ending it has in the catalogue. Null when we don't sell the
     * ending, or it doesn't allow such a name. Whether it is to be a new one, for which the ending has to be open, or moves here is
     * for the caller to know.
     *
     * @return array{0: Tld, 1: string}|null
     */
    public function orderable(string $typed): ?array
    {
        $name = LocaleFormat::domainToAscii($typed);
        $parsed = $name === null ? null : $this->parse(LocaleFormat::domain($name));

        if ($name === null || $parsed === null) {
            return null;
        }

        $tld = Tld::query()->where('name', explode('.', $name, 2)[1])->where('is_active', true)->first();
        $isPlain = preg_match('/[^a-z0-9-]/', $parsed[0]) !== 1;

        return $tld !== null && ($isPlain || $this->allowsIdn($tld, $parsed[0])) ? [$tld, $name] : null;
    }

    /**
     * Asks the registries about names a search has already shown, for the answers that had not arrived yet.
     *
     * @param  list<string>  $domains
     * @return array<string, SearchResult> Keyed by domain; only the ones that answered
     */
    public function resolve(array $domains): array
    {
        $endings = [];

        foreach ($domains as $domain) {
            $ending = mb_strtolower((string) (explode('.', mb_strtolower($domain), 2)[1] ?? ''));

            if ($ending !== '') {
                $endings[$ending] = true;
            }
        }

        $tlds = Tld::query()->whereIn('name', array_keys($endings))->where(Tld::OPEN)->get()->keyBy('name');

        /** @var list<array{0: Tld, 1: string}> $candidates */
        $candidates = [];

        foreach ($domains as $domain) {
            $domain = mb_strtolower($domain);
            $tld = $tlds->get((string) (explode('.', $domain, 2)[1] ?? ''));

            if ($tld instanceof Tld) {
                $candidates[] = [$tld, $domain];
            }
        }

        if ($candidates === []) {
            return [];
        }

        [$statuses, $refused] = $this->availability($candidates);
        $resolved = [];

        foreach ($candidates as [$tld, $ascii]) {
            $status = $statuses[$ascii] ?? null;

            if ($status === null && in_array($tld->backend->value, $refused, true)) {
                $status = SearchResult::UNKNOWN;
            }

            if ($status !== null) {
                $resolved[$ascii] = $this->result($tld, $ascii, $status);
            }
        }

        return $resolved;
    }

    private function result(Tld $tld, string $ascii, string $status): SearchResult
    {
        $available = $status === SearchResult::AVAILABLE;

        return new SearchResult(
            domain: $ascii,
            label: explode('.', LocaleFormat::domain($ascii))[0],
            tld: $tld->name,
            direct: self::isDirect($tld),
            status: $status,
            priceCents: $available ? $this->prices->quote($tld, PriceAction::Register, 1)?->priceCents : null,
            renewalCents: $available ? $this->prices->quote($tld, PriceAction::Renew, 1)?->priceCents : null,
        );
    }

    /**
     * Endings with new names: the one typed first, then direct registries (.fi, .ax), featured order, then by name.
     *
     * @return Collection<int, Tld>
     */
    public function orderedTlds(?string $preferred = null): Collection
    {
        $featured = array_values(config()->array('northname.storefront.featured_tlds'));

        return Tld::query()
            ->where(Tld::OPEN)
            ->get()
            ->sortBy(function (Tld $tld) use ($preferred, $featured): string {
                $position = array_search($tld->name, $featured, true);

                return sprintf(
                    '%d-%d-%02d-%s',
                    $tld->name === $preferred ? 0 : 1,
                    self::isDirect($tld) ? 0 : 1,
                    $position === false ? 99 : (int) $position,
                    $tld->name,
                );
            })
            ->values();
    }

    /**
     * .fi and .ax: Northname is the registrar itself. Everything else goes through the wholesale partner.
     */
    public static function isDirect(Tld $tld): bool
    {
        return $tld->backend === BackendName::FiEpp || $tld->backend === BackendName::AxManual;
    }

    /**
     * What people type (a name, a domain, even a URL) → [label, ending typed or null], or null when the label can't
     * be a domain name: letters, digits and hyphens, 2 to 63 characters, no hyphen at either end.
     *
     * @return array{0: string, 1: string|null}|null
     */
    public function parse(string $query): ?array
    {
        $query = mb_strtolower(trim($query));
        $query = (string) preg_replace('#^[a-z][a-z0-9+.-]*://#', '', $query);
        $query = explode('/', $query, 2)[0];
        $query = (string) preg_replace('/\s+/u', '', $query);

        if (str_starts_with($query, 'www.')) {
            $query = substr($query, 4);
        }

        $parts = explode('.', rtrim($query, '.'), 2);
        $label = $parts[0];
        $preferred = isset($parts[1]) && $parts[1] !== '' ? $parts[1] : null;
        $length = mb_strlen($label);

        if ($length < 2 || $length > 63 || preg_match('/^[\p{L}\p{N}](?:[\p{L}\p{N}-]*[\p{L}\p{N}])?$/u', $label) !== 1) {
            return null;
        }

        return [$label, $preferred];
    }

    private function allowsIdn(Tld $tld, string $label): bool
    {
        if (! $tld->supports_idn) {
            return false;
        }

        $allowed = mb_str_split((string) $tld->idn_characters);

        foreach (mb_str_split($label) as $character) {
            if (preg_match('/^[a-z0-9-]$/', $character) !== 1 && ! in_array($character, $allowed, true)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param  list<array{0: Tld, 1: string}>  $candidates
     * @param  bool  $ask  False reads the cache only, so nothing waits on a registry
     * @return array{0: array<string, string>, 1: list<string>} Domain => status, and the backends that refused
     */
    private function availability(array $candidates, bool $ask = true): array
    {
        $seconds = config()->integer('northname.storefront.availability_cache_seconds');
        $byBackend = [];
        $statuses = [];
        $refused = [];

        foreach ($candidates as [$tld, $ascii]) {
            $cached = Cache::get('domain-availability:'.$ascii);

            if (is_string($cached)) {
                $statuses[$ascii] = $cached;
            } elseif ($ask) {
                $byBackend[$tld->backend->value][] = $ascii;
            }
        }

        foreach ($byBackend as $backend => $names) {
            try {
                $checked = $this->backends->for(BackendName::from($backend))->check($names);
            } catch (Throwable $exception) {
                // A registry that can't answer makes those endings "try later", never a broken page.
                if (! $exception instanceof RegistryError) {
                    report($exception);
                }

                $refused[] = $backend;

                continue;
            }

            foreach ($names as $name) {
                $availability = $checked[$name] ?? null;

                if ($availability === null) {
                    continue;
                }

                $status = match (true) {
                    // Asked, and it wouldn't say: kept like any answer, so that it isn't asked every second.
                    $availability->unknown => SearchResult::UNKNOWN,
                    $availability->premium => SearchResult::PREMIUM,
                    $availability->available => SearchResult::AVAILABLE,
                    default => SearchResult::TAKEN,
                };

                Cache::put('domain-availability:'.$name, $status, $seconds);
                $statuses[$name] = $status;
            }
        }

        return [$statuses, $refused];
    }
}
