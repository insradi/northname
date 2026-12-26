<?php

namespace App\Registry;

enum RegistryErrorKind: string
{
    /** Temporary (connection, rate limit, registry maintenance): the pipeline retries with backoff. */
    case Retryable = 'retryable';

    /** The registry said no (name taken, wrong auth code): the operation fails and its order item is refunded. */
    case Permanent = 'permanent';

    /** Neither retrying nor refunding is safe or possible (missing adapter, setting or contact): staff decide. */
    case NeedsHuman = 'needs_human';

    /**
     * Not a failure: the work is now with a person and the operation waits for them to report the result. Used by
     * the .ax queue (P23), where every change is made by hand at the registry's portal.
     */
    case Waiting = 'waiting';
}
