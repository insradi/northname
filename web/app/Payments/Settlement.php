<?php

namespace App\Payments;

use App\Models\Payment;

/**
 * What recording a payment did.
 */
final class Settlement
{
    /** The request is now paid (any excess went to credit). */
    public const PAID = 'paid';

    /** Less than the amount due arrived; the request stays open. */
    public const PARTIAL = 'partial';

    /** The request was no longer open, so the whole payment went to account credit. */
    public const CREDITED = 'credited';

    /** This gateway reference was recorded before; nothing changed. */
    public const DUPLICATE = 'duplicate';

    public function __construct(
        public readonly Payment $payment,
        public readonly string $outcome,
        public readonly int $creditedCents = 0,
        public readonly int $remainingCents = 0,
    ) {}
}
