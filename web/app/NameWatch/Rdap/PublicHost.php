<?php

namespace App\NameWatch\Rdap;

use App\Health\HealthContext;

/**
 * Where a host named by somebody else's answer is (P65), if anybody on the internet can reach it there. The address of a
 * registrar's record comes out of a registry's answer, and must not lead into our own network.
 */
class PublicHost
{
    public function address(string $host): ?string
    {
        $found = gethostbynamel($host) ?: [];

        // Every one of them: a name with one address inside doesn't get in through another.
        return $found !== [] && array_all($found, fn (string $address): bool => HealthContext::isPublic($address)) ? $found[0] : null;
    }
}
