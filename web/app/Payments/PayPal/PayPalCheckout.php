<?php

namespace App\Payments\PayPal;

use App\Enums\PaymentGateway;
use App\Enums\PaymentRequestStatus;
use App\Models\PaymentRequest;
use App\Notifications\OrderPlaced;
use App\Payments\PaymentSettlement;
use App\Payments\Settlement;
use App\Support\Brand;
use LogicException;

/**
 * Paying a payment request with PayPal (P32).
 *
 * start() creates a PayPal order for what is still due and returns PayPal's approval page; the customer comes back to
 * the return page, where capture() takes the money and hands it to PaymentSettlement. The capture's ID is the payment
 * reference, so the return page and the PAYMENT.CAPTURE.COMPLETED webhook can both record it without counting twice.
 */
class PayPalCheckout
{
    public function __construct(
        private readonly PayPalApi $api,
        private readonly PaymentSettlement $settlement,
    ) {}

    /**
     * @return string The PayPal page where the customer approves the payment
     */
    public function start(PaymentRequest $request, string $returnUrl, string $cancelUrl, string $locale): string
    {
        if ($request->gateway !== PaymentGateway::PayPal || $request->status !== PaymentRequestStatus::Open) {
            throw new LogicException("Payment request {$request->uuid} is not an open PayPal request.");
        }

        $due = $this->settlement->remainingCents($request);
        $order = $request->order;
        $number = $order === null ? strtoupper(substr((string) $request->uuid, -8)) : OrderPlaced::number($order);

        $response = $this->api->createOrder([
            'intent' => 'CAPTURE',
            'purchase_units' => [[
                'reference_id' => (string) $request->uuid,
                'custom_id' => (string) $request->uuid,
                // PayPal refuses a second payment with the same invoice ID, so each attempt gets its own suffix.
                'invoice_id' => 'NN-'.$number.'-'.substr(bin2hex(random_bytes(3)), 0, 6),
                'description' => Brand::name().' order '.$number,
                'amount' => ['currency_code' => 'EUR', 'value' => PayPalAmount::value($due)],
            ]],
            'payment_source' => [
                'paypal' => [
                    'experience_context' => [
                        'brand_name' => Brand::name(),
                        // PayPal knows these regional variants; its list has no sv-FI.
                        'locale' => match ($locale) {
                            'fi' => 'fi-FI',
                            'sv' => 'sv-SE',
                            default => 'en-GB',
                        },
                        'shipping_preference' => 'NO_SHIPPING',
                        'user_action' => 'PAY_NOW',
                        'return_url' => $returnUrl,
                        'cancel_url' => $cancelUrl,
                    ],
                ],
            ],
        ], 'nn-order-'.$request->uuid.'-'.bin2hex(random_bytes(4)));

        $orderId = $response['id'] ?? null;
        $approve = null;

        foreach (is_array($response['links'] ?? null) ? $response['links'] : [] as $link) {
            if (is_array($link) && in_array($link['rel'] ?? null, ['payer-action', 'approve'], true) && is_string($link['href'] ?? null)) {
                $approve = $link['href'];
            }
        }

        if (! is_string($orderId) || $approve === null) {
            throw new PayPalError('PayPal created no order to approve.');
        }

        $request->update(['reference' => $orderId]);

        return $approve;
    }

    /**
     * Captures an approved PayPal order. Returns null while PayPal holds the payment as pending: its webhook
     * records it once it completes.
     */
    public function capture(PaymentRequest $request, string $orderId): ?Settlement
    {
        if ($request->reference !== $orderId) {
            throw new LogicException('That PayPal order does not belong to this payment request.');
        }

        try {
            $response = $this->api->captureOrder($orderId, 'nn-capture-'.$orderId);
        } catch (PayPalError $error) {
            // A second visit to the return page: the order was captured before, so read the capture instead.
            if ($error->issue !== 'ORDER_ALREADY_CAPTURED') {
                throw $error;
            }

            $response = $this->api->getOrder($orderId);
        }

        $capture = $response['purchase_units'][0]['payments']['captures'][0] ?? null;

        return is_array($capture) ? $this->recordCapture($capture, $response) : null;
    }

    /**
     * Records a completed capture for the request named in its custom_id. Used by the return page and the webhook.
     *
     * @param  array<array-key, mixed>  $capture
     * @param  array<array-key, mixed>  $order
     */
    public function recordCapture(array $capture, array $order = []): ?Settlement
    {
        $captureId = $capture['id'] ?? null;
        $customId = $capture['custom_id'] ?? ($order['purchase_units'][0]['custom_id'] ?? null);
        $cents = PayPalAmount::euroCents($capture['amount'] ?? null);

        if (($capture['status'] ?? null) !== 'COMPLETED' || ! is_string($captureId) || ! is_string($customId) || $cents === null) {
            return null;
        }

        $request = PaymentRequest::query()
            ->where('uuid', $customId)
            ->where('gateway', PaymentGateway::PayPal->value)
            ->first();

        if ($request === null) {
            throw new LogicException("PayPal capture {$captureId} names no PayPal payment request of ours.");
        }

        // Only what the settlement needs later; the payer's name and email stay at PayPal.
        return $this->settlement->receive($request, $cents, $captureId, null, [
            'paypal_order_id' => is_string($order['id'] ?? null) ? $order['id'] : null,
            'capture_id' => $captureId,
            'status' => 'COMPLETED',
        ]);
    }
}
