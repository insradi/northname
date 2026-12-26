<?php

namespace App\Registry;

/**
 * A registry, or a registrar we resell, that lets us keep a domain's holder out of the public record (WHOIS and RDAP, P67).
 * The others decide it by themselves: the .fi and .ax registries publish nothing about a private person, for one.
 *
 * Called only by the pipeline, like everything on RegistryBackend, and failures are RegistryErrors. Asking for what is
 * already so is not an error.
 */
interface HidesHolders
{
    /**
     * @param  bool  $hidden  False shows the holder to everyone, so only the holder's own yes may lead here
     */
    public function setPrivacy(string $domain, bool $hidden): void;
}
