<?php

namespace App\Http\Controllers;

use App\Enums\PaymentGateway;
use App\Enums\PaymentRequestStatus;
use App\Models\PaymentRequest;
use App\Models\User;
use App\Payments\BtcPay\BtcPayCheckout;
use App\Payments\BtcPay\BtcPayError;
use App\Payments\BtcPay\BtcPayWebhooks;
use App\Payments\Settlement;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * BTCPay's customer pages and webhook (P33): start (off to BTCPay's checkout), return, and the webhook.
 */
class BtcPayController
{
    public function start(Request $request, PaymentRequest $paymentRequest, BtcPayCheckout $checkout): RedirectResponse
    {
        $user = $request->user();

        abort_unless(
            $user instanceof User
            && $paymentRequest->order !== null
            && $paymentRequest->gateway === PaymentGateway::Btcpay
            && $user->accounts()->whereKey($paymentRequest->account_id)->exists(),
            404,
        );

        if ($paymentRequest->status !== PaymentRequestStatus::Open) {
            return $this->toOrder($paymentRequest, __('This order is no longer waiting for payment.'));
        }

        try {
            $link = $checkout->start($paymentRequest, route('payments.btcpay.return', $paymentRequest->uuid), app()->getLocale());
        } catch (BtcPayError $error) {
            Log::warning('BTCPay invoice could not be created.', ['payment_request' => $paymentRequest->uuid, 'error' => $error->getMessage()]);

            return $this->toOrder($paymentRequest, __('The bitcoin payment page could not be opened. Please try again in a moment.'));
        }

        return redirect()->away($link);
    }

    /**
     * BTCPay sends the customer back here. Nothing in the URL is trusted: the invoice is read from BTCPay.
     */
    public function return(PaymentRequest $paymentRequest, BtcPayCheckout $checkout): RedirectResponse
    {
        abort_unless($paymentRequest->gateway === PaymentGateway::Btcpay, 404);

        if (! is_string($paymentRequest->reference) || $paymentRequest->reference === '') {
            return $this->toOrder($paymentRequest, __('This order is no longer waiting for payment.'));
        }

        try {
            $state = $checkout->sync($paymentRequest->reference);
        } catch (Throwable $exception) {
            Log::warning('BTCPay invoice could not be read on return.', ['payment_request' => $paymentRequest->uuid, 'error' => $exception->getMessage()]);

            return $this->toOrder($paymentRequest, __('We could not check your bitcoin payment just now. We will email you as soon as it arrives.'));
        }

        $paymentRequest->refresh();

        $message = match (true) {
            $paymentRequest->status === PaymentRequestStatus::Paid => __('Thank you, your payment arrived.'),
            $state->settlement?->outcome === Settlement::PARTIAL => __('Part of the payment arrived. Please pay the rest.'),
            $state->status === 'Processing' => __('Your bitcoin payment has been seen and is waiting for confirmation. We will email you when it is confirmed.'),
            $state->status === 'Expired' => __('The bitcoin payment page expired before a payment arrived. You can try again.'),
            default => __('We have not seen your bitcoin payment yet. If you sent it, we will email you when it arrives.'),
        };

        return $this->toOrder($paymentRequest, $message);
    }

    public function webhook(Request $request, BtcPayWebhooks $webhooks): Response
    {
        $signature = $request->header('BTCPay-Sig');

        return response('', $webhooks->handle(is_string($signature) ? $signature : null, $request->getContent()));
    }

    private function toOrder(PaymentRequest $paymentRequest, string $status): RedirectResponse
    {
        $order = $paymentRequest->order;

        return $order === null
            ? redirect()->route('account')->with('status', $status)
            : redirect()->route('account.orders.show', $order->uuid)->with('status', $status);
    }
}
