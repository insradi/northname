<?php

namespace App\Registry;

use App\Registry\Data\TransferAwayList;

/**
 * A registry that reports requests to move a domain to another registrar and lets the losing registrar deny them
 * (P49): gTLDs through Dynadot, where a transfer waits five days before it goes through by itself. .fi and .ax move
 * only with a transfer key, so for them revealing the key is the moment to alert.
 *
 * Called only by the pipeline, like everything on RegistryBackend, and failures are RegistryErrors.
 */
interface TransfersAway
{
    /**
     * The transfer-away requests the registry holds for the domain; none is an empty list, not an error.
     */
    public function transfersAway(string $domain): TransferAwayList;

    /**
     * Denies one pending request, by the registry's reference for it.
     */
    public function denyTransferAway(string $domain, string $reference): void;
}
