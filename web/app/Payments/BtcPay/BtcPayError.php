<?php

namespace App\Payments\BtcPay;

use RuntimeException;

/**
 * A BTCPay call that failed. The message is safe for staff and logs: BTCPay's error code and message.
 */
class BtcPayError extends RuntimeException
{
    public function __construct(string $message, public readonly ?string $errorCode = null, public readonly int $status = 0)
    {
        parent::__construct($message);
    }
}
