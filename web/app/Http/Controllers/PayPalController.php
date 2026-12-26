<?php

namespace App\Http\Controllers;

use App\Enums\PaymentGateway;
use App\Enums\PaymentRequestStatus;
use App\Models\PaymentRequest;
use App\Models\User;
use App\Payments\PayPal\PayPalCheckout;
use App\Payments\PayPal\PayPalError;
use App\Payments\PayPal\PayPalWebhooks;
use App\Payments\Settlement;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;

/**
 * PayPal's customer pages and webhook (P32): start (off to PayPal), return (capture), cancel, and the webhook.
 */
class PayPalController
{
    public function start(Request $request, PaymentRequest $paymentRequest, PayPalCheckout $checkout): RedirectResponse
    {
        $user = $request->user();
        $order = $paymentRequest->order;

        abort_unless(
            $user instanceof User
            && $order !== null
            && $paymentRequest->gateway === PaymentGateway::PayPal
            && $user->accounts()->whereKey($paymentRequest->account_id)->exists(),
            404,
        );

        if ($paymentRequest->status !== PaymentRequestStatus::Open) {
            return $this->toOrder($paymentRequest, __('This order is no longer waiting for payment.'));
        }

        try {
            $approveUrl = $checkout->start(
                $paymentRequest,
                route('payments.paypal.return'),
                route('payments.paypal.cancel', $paymentRequest->uuid),
                app()->getLocale(),
            );
        } catch (PayPalError $error) {
            Log::warning('PayPal order could not be created.', ['payment_request' => $paymentRequest->uuid, 'error' => $error->getMessage()]);

            return $this->toOrder($paymentRequest, __('PayPal could not be reached. Please try again in a moment.'));
        }

        return redirect()->away($approveUrl);
    }

    /**
     * PayPal sends the customer back with the order ID in "token".
     */
    public function return(Request $request, PayPalCheckout $checkout): RedirectResponse
    {
        $token = $request->query('token');

        $paymentRequest = is_string($token) && $token !== ''
            ? PaymentRequest::query()->where('gateway', PaymentGateway::PayPal->value)->where('reference', $token)->first()
            : null;

        abort_if($paymentRequest === null, 404);

        if ($paymentRequest->status !== PaymentRequestStatus::Open) {
            // Paid already (a reload of this page, or the webhook was faster), or the order ran out of time.
            return $this->toOrder($paymentRequest, $paymentRequest->status === PaymentRequestStatus::Paid
                ? __('Thank you, your payment arrived.')
                : __('This order is no longer waiting for payment.'));
        }

        try {
            $settlement = $checkout->capture($paymentRequest, (string) $token);
        } catch (PayPalError $error) {
            Log::warning('PayPal capture failed.', ['payment_request' => $paymentRequest->uuid, 'error' => $error->getMessage()]);

            return $this->toOrder($paymentRequest, $error->issue === 'INSTRUMENT_DECLINED'
                ? __('PayPal declined the payment method. Please try again with another one.')
                : __('The PayPal payment did not go through. Nothing was charged; please try again.'));
        }

        return $this->toOrder($paymentRequest, match ($settlement?->outcome) {
            null => __('PayPal is still processing your payment. We will email you when it arrives.'),
            Settlement::PARTIAL => __('Part of the payment arrived. Please pay the rest.'),
            default => __('Thank you, your payment arrived.'),
        });
    }

    public function cancel(Request $request, PaymentRequest $paymentRequest): RedirectResponse
    {
        abort_unless($paymentRequest->gateway === PaymentGateway::PayPal, 404);

        return $this->toOrder($paymentRequest, __('The PayPal payment was cancelled. Nothing was charged; you can try again.'));
    }

    public function webhook(Request $request, PayPalWebhooks $webhooks): Response
    {
        $headers = [];

        foreach (['paypal-auth-algo', 'paypal-cert-url', 'paypal-transmission-id', 'paypal-transmission-sig', 'paypal-transmission-time'] as $name) {
            $value = $request->header($name);
            $headers[$name] = is_string($value) ? $value : null;
        }

        return response('', $webhooks->handle($headers, $request->getContent()));
    }

    private function toOrder(PaymentRequest $paymentRequest, string $status): RedirectResponse
    {
        $order = $paymentRequest->order;

        return $order === null
            ? redirect()->route('account')->with('status', $status)
            : redirect()->route('account.orders.show', $order->uuid)->with('status', $status);
    }
}
