<?php

namespace App\Health\Tls;

use App\Enums\TlsState;
use Carbon\CarbonImmutable;

/**
 * Certificates from memory, for tests (P64): a host that was given nothing has a valid certificate for itself,
 * sixty days from expiry.
 */
class FakeTlsProbe implements TlsProbe
{
    /** @var array<string, TlsResult> */
    private array $results = [];

    /** @var list<string> */
    public array $inspected = [];

    public function set(string $host, TlsResult $result): self
    {
        $this->results[strtolower($host)] = $result;

        return $this;
    }

    public function inspect(string $host, string $address): TlsResult
    {
        $this->inspected[] = "{$host} {$address}";

        return $this->results[strtolower($host)] ?? new TlsResult(TlsState::Valid, CarbonImmutable::now()->addDays(60), [$host], 'Fake CA');
    }
}
