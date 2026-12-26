<?php

namespace App\ClientArea;

use Carbon\CarbonInterface;

/**
 * Where a domain's transfer code stands for the customer (P40): nothing asked for, on its way from the registry, not
 * given, or ready to be shown. Locking the domain again afterwards (which removes a .fi transfer key) makes an old
 * code useless, so it counts as nothing asked for.
 */
final readonly class TransferCodeState
{
    public const NONE = 'none';

    public const PENDING = 'pending';

    public const FAILED = 'failed';

    public const READY = 'ready';

    public function __construct(
        public string $status,
        public ?CarbonInterface $fetchedAt = null,
    ) {}

    public function isReady(): bool
    {
        return $this->status === self::READY;
    }
}
