<?php

namespace App\Payments;

use App\Enums\PaymentGateway;
use App\Enums\PaymentRequestStatus;
use App\Models\Order;
use App\Models\PaymentRequest;

/**
 * Opens the payment request for an order, with the gateway's own preparation (a bank reference, …).
 */
class PaymentRequests
{
    public function __construct(private readonly Gateways $gateways) {}

    public function open(Order $order, PaymentGateway $gateway): PaymentRequest
    {
        $request = $order->paymentRequests()->create([
            'account_id' => $order->account_id,
            'gateway' => $gateway,
            'status' => PaymentRequestStatus::Open,
            'amount_cents' => $order->total_cents,
            'currency' => 'EUR',
            'expires_at' => $order->expires_at,
        ]);

        $this->gateways->for($gateway)->prepare($request);

        return $request;
    }
}
