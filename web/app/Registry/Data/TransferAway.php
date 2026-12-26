<?php

namespace App\Registry\Data;

/**
 * One request to move a domain to another registrar, as the registry lists it.
 */
final readonly class TransferAway
{
    /**
     * @param  string  $reference  The registry's own reference (Dynadot's order ID); needed to deny it
     * @param  string  $registryStatus  The registry's status text, kept as it was
     */
    public function __construct(
        public string $reference,
        public TransferAwayState $state,
        public string $registryStatus = '',
    ) {}
}
