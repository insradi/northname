<?php

namespace App\Registry;

use App\Enums\RegistryBackend as BackendName;
use App\Registry\Fake\FakeBackend;
use Closure;
use Illuminate\Contracts\Container\Container;

/**
 * Picks the adapter for a TLD's backend. Adapters register themselves with extend(): Dynadot (P21), the .ax
 * manual queue (P23) and Traficom EPP via node (P24). A backend without an adapter hands its operations to
 * staff instead of failing them.
 */
class BackendManager
{
    /** @var array<string, Closure(Container): RegistryBackend> */
    private array $factories = [];

    /** @var array<string, RegistryBackend> */
    private array $resolved = [];

    private ?FakeBackend $fake = null;

    public function __construct(private readonly Container $container) {}

    /**
     * @param  Closure(Container): RegistryBackend  $factory
     */
    public function extend(BackendName $backend, Closure $factory): void
    {
        $this->factories[$backend->value] = $factory;
        unset($this->resolved[$backend->value]);
    }

    public function for(BackendName $backend): RegistryBackend
    {
        if ($this->fake !== null) {
            return $this->fake;
        }

        if (isset($this->resolved[$backend->value])) {
            return $this->resolved[$backend->value];
        }

        $factory = $this->factories[$backend->value] ?? null;

        if ($factory === null) {
            throw RegistryError::needsHuman(
                RegistryError::BACKEND_NOT_AVAILABLE,
                "No adapter is installed for the {$backend->value} backend yet.",
            );
        }

        return $this->resolved[$backend->value] = $factory($this->container);
    }

    /**
     * Route every backend to one in-memory FakeBackend (tests).
     */
    public function fake(?FakeBackend $fake = null): FakeBackend
    {
        return $this->fake = $fake ?? new FakeBackend;
    }
}
