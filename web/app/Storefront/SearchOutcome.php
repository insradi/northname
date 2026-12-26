<?php

namespace App\Storefront;

final readonly class SearchOutcome
{
    public const OK = 'ok';

    public const INVALID = 'invalid';

    public const NO_ENDINGS = 'no_endings';

    /**
     * @param  list<SearchResult>  $results
     * @param  bool  $unchecked  A registry refused to answer, so those endings say "try later"
     * @param  bool  $hasMore  More endings can be asked for (P29)
     * @param  string  $over  The ending somebody typed, when it gives out no new names (P73); it isn't among the results
     */
    public function __construct(
        public string $status,
        public string $label = '',
        public bool $idn = false,
        public array $results = [],
        public bool $unchecked = false,
        public bool $hasMore = false,
        public int $total = 0,
        public string $over = '',
    ) {}

    public function availableCount(): int
    {
        return count(array_filter($this->results, fn (SearchResult $result): bool => $result->status === SearchResult::AVAILABLE));
    }

    /**
     * Endings whose answer has not arrived yet.
     */
    public function pendingCount(): int
    {
        return count(array_filter($this->results, fn (SearchResult $result): bool => $result->status === SearchResult::CHECKING));
    }
}
