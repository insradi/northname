<?php

namespace App\Http\Controllers;

use App\Checkout\Withdrawals;
use App\ClientArea\CurrentAccount;
use App\Enums\OrderStatus;
use App\Enums\PaymentRequestStatus;
use App\Http\Controllers\Concerns\UsesCurrentAccount;
use App\Models\Order;
use App\Payments\Gateways;
use App\Payments\PaymentSettlement;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

/**
 * A customer's orders (P40): the list for the account they are working in, and one order with its state and, while
 * it waits for payment, how to pay.
 */
class AccountOrderController
{
    use UsesCurrentAccount;

    public function index(Request $request): View
    {
        $account = $this->currentAccount($request);
        $waiting = $request->query('status') === 'waiting';
        $query = $account->orders()->with('items')->latest('id');

        if ($waiting) {
            $query->where('status', OrderStatus::PendingPayment->value);
        }

        return view('account.orders', [
            'orders' => $query->paginate(config()->integer('northname.client_area.per_page'))->withQueryString(),
            'waiting' => $waiting,
        ]);
    }

    public function show(Request $request, Order $order, Gateways $gateways, PaymentSettlement $settlement, CurrentAccount $current): View
    {
        $user = $this->customer($request);
        $account = $user->accounts()->whereKey($order->account_id)->first();

        // Only members of the account that placed the order; a 404 so order IDs can't be probed.
        abort_unless($account !== null, 404);

        // An order from another of the customer's accounts (a link in an email) switches to that account.
        $current->open($user, $account);

        $order->load(['items', 'agreements', 'contact', 'paymentRequests' => fn ($query) => $query->latest('id')]);
        $paymentRequest = $order->paymentRequests->first();
        $instructions = null;

        if ($order->status === OrderStatus::PendingPayment
            && $paymentRequest !== null
            && $paymentRequest->status === PaymentRequestStatus::Open
            && $gateways->has($paymentRequest->gateway)) {
            $instructions = $gateways->for($paymentRequest->gateway)->instructions($paymentRequest);
        }

        return view('account.order', [
            'order' => $order,
            'paymentRequest' => $paymentRequest,
            'instructions' => $instructions,
            'paidCents' => $paymentRequest === null ? 0 : $settlement->paidCents($paymentRequest),
            // The withdrawal function (P50), while the order can be withdrawn from.
            'withdrawBy' => Withdrawals::available($order) ? Withdrawals::deadline($order) : null,
        ]);
    }
}
