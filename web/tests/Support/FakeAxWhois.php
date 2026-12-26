<?php

namespace Tests\Support;

use App\Registry\Ax\AxWhoisTransport;
use App\Registry\RegistryError;

/**
 * Answers whois queries from the recorded fixtures in tests/Fixtures/ax instead of talking to whois.ax.
 */
final class FakeAxWhois implements AxWhoisTransport
{
    /** @var array<string, string> Domain => fixture name */
    private array $answers = [];

    /** @var list<string> */
    public array $asked = [];

    private bool $broken = false;

    /**
     * @param  array<string, string>  $answers  Domain => fixture file name without .txt; unlisted names are free.
     */
    public function __construct(array $answers = [])
    {
        $this->answers = $answers;
    }

    public function breaks(): self
    {
        $this->broken = true;

        return $this;
    }

    public function query(string $domain): string
    {
        $this->asked[] = $domain;

        if ($this->broken) {
            throw RegistryError::retryable(RegistryError::CONNECTION_FAILED, 'The .ax whois service did not answer.', 60);
        }

        return (string) file_get_contents(base_path('tests/Fixtures/ax/'.($this->answers[$domain] ?? 'not-found').'.txt'));
    }
}
