<?php

namespace App\Http\Controllers\Concerns;

use App\Enums\PaymentRequestStatus;
use App\Models\Order;
use App\Payments\Gateways;
use Illuminate\Http\RedirectResponse;

/**
 * After an order has been placed in the client area, as after checkout: a gateway with its own payment page (PayPal, BTCPay)
 * goes straight there, anything else to the order's page, which has the instructions.
 */
trait SendsToPayment
{
    protected function toPayment(Order $order, Gateways $gateways): RedirectResponse
    {
        $paymentRequest = $order->paymentRequests()->latest('id')->first();

        if ($paymentRequest !== null && $paymentRequest->status === PaymentRequestStatus::Open && $gateways->has($paymentRequest->gateway)) {
            $redirectUrl = $gateways->for($paymentRequest->gateway)->instructions($paymentRequest)->redirectUrl;

            if ($redirectUrl !== null) {
                return redirect()->to($redirectUrl);
            }
        }

        return redirect()->route('account.orders.show', $order->uuid);
    }

    /**
     * No payment method is chosen in advance, and we start only when asked to (P50).
     *
     * @return array<string, string>
     */
    protected static function orderMessages(): array
    {
        return [
            'gateway.required' => __('Choose a payment method.'),
            'start_now.accepted' => __('Tick the box that asks us to start at once.'),
        ];
    }
}
