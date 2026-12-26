<?php

namespace App\Registry;

/**
 * A registry that lets the registrar put a domain on hold (EPP `clientHold`): it leaves the zone, so it stops resolving,
 * but stays registered to its holder (P48, suspension for abuse). Registries without it are suspended by staff in the
 * registry's own panel (App\Abuse\DomainSuspensions).
 *
 * Called only by the pipeline, like everything on RegistryBackend, and failures are RegistryErrors.
 */
interface HoldsDomains
{
    public function setHold(string $domain, bool $held): void;
}
