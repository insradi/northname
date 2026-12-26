<?php

namespace App\Payments\BtcPay;

use App\Models\PaymentRequest;
use App\Payments\Settlement;

/**
 * What BTCPay says about an invoice, and what syncing it recorded (null: nothing new).
 */
final class BtcPayInvoiceState
{
    public function __construct(
        public readonly string $status,
        public readonly string $additionalStatus,
        public readonly ?PaymentRequest $request,
        public readonly ?Settlement $settlement,
    ) {}
}
