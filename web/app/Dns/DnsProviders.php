<?php

namespace App\Dns;

use App\Dns\Fake\FakeDnsProvider;
use Closure;
use Illuminate\Contracts\Container\Container;

/**
 * Picks a zone's DNS provider (P41) by the name stored on it (`dns_zones.provider`): new zones get
 * `northname.dns.provider`. Adapters register with extend(): PowerDNS, and the Bunny DNS stub.
 */
class DnsProviders
{
    /** @var array<string, Closure(Container): DnsProvider> */
    private array $factories = [];

    /** @var array<string, DnsProvider> */
    private array $resolved = [];

    private ?FakeDnsProvider $fake = null;

    public function __construct(private readonly Container $container) {}

    /**
     * @param  Closure(Container): DnsProvider  $factory
     */
    public function extend(string $name, Closure $factory): void
    {
        $this->factories[$name] = $factory;
        unset($this->resolved[$name]);
    }

    public function for(string $name): DnsProvider
    {
        if ($this->fake !== null) {
            return $this->fake;
        }

        if (isset($this->resolved[$name])) {
            return $this->resolved[$name];
        }

        $factory = $this->factories[$name] ?? null;

        if ($factory === null) {
            throw DnsError::permanent(DnsError::NOT_SUPPORTED, "No DNS provider called {$name} is installed.");
        }

        return $this->resolved[$name] = $factory($this->container);
    }

    /**
     * The provider new zones are published with.
     */
    public function default(): string
    {
        return config()->string('northname.dns.provider');
    }

    /**
     * Route every zone to one in-memory FakeDnsProvider (tests).
     */
    public function fake(?FakeDnsProvider $fake = null): FakeDnsProvider
    {
        return $this->fake = $fake ?? new FakeDnsProvider;
    }
}
