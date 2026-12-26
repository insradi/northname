<?php

namespace App\Payments\Contracts;

use App\Models\Payment;
use App\Models\Refund;
use App\Models\User;
use LogicException;

/**
 * A gateway that can pay money back to where it came from (PayPal, BTCPay). Staff use it from the payment page.
 */
interface RefundsToOriginalMethod
{
    public function refundableCents(Payment $payment): int;

    /**
     * @throws LogicException when the amount is not refundable, or the refunded top-up credit is already spent
     */
    public function refund(Payment $payment, int $cents, string $reason, User $staff): Refund;
}
