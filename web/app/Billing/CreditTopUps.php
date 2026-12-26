<?php

namespace App\Billing;

use App\Checkout\CheckoutProblem;
use App\Checkout\PaymentMethods;
use App\Enums\OrderItemStatus;
use App\Enums\OrderItemType;
use App\Enums\OrderStatus;
use App\Enums\PaymentGateway;
use App\Models\Account;
use App\Models\Order;
use App\Models\User;
use App\Notifications\OrderPlaced;
use App\Payments\PaymentRequests;
use App\Support\Audit;
use App\Support\Localization\LocaleFormat;
use Illuminate\Support\Facades\DB;

/**
 * Adding account credit (P31): an order with one credit_topup item, paid like any other order. Once paid,
 * OrderFulfilment writes the ledger entry.
 */
class CreditTopUps
{
    public function __construct(
        private readonly PaymentMethods $methods,
        private readonly PaymentRequests $paymentRequests,
    ) {}

    /**
     * @throws CheckoutProblem
     */
    public function start(Account $account, User $user, int $amountCents, PaymentGateway $gateway): Order
    {
        $min = config()->integer('northname.credit.top_up_min_cents');
        $max = config()->integer('northname.credit.top_up_max_cents');

        if ($amountCents < $min || $amountCents > $max) {
            throw new CheckoutProblem(__('Add between :min and :max.', ['min' => LocaleFormat::money($min), 'max' => LocaleFormat::money($max)]));
        }

        if (! array_key_exists($gateway->value, $this->methods->forTopUp())) {
            throw new CheckoutProblem(__('That payment method is not available. Choose another one.'));
        }

        $hours = $this->methods->paymentHours($gateway);

        $order = DB::transaction(function () use ($account, $user, $amountCents, $gateway, $hours): Order {
            $order = Order::create([
                'account_id' => $account->id,
                'user_id' => $user->id,
                'status' => OrderStatus::PendingPayment,
                'currency' => 'EUR',
                'subtotal_cents' => $amountCents,
                'vat_cents' => 0,
                'total_cents' => $amountCents,
                'placed_at' => now(),
                'expires_at' => now()->addHours($hours),
            ]);

            $order->items()->create([
                'type' => OrderItemType::CreditTopUp,
                'amount_cents' => $amountCents,
                'status' => OrderItemStatus::Pending,
            ]);

            $this->paymentRequests->open($order, $gateway);

            Audit::record('credit.top_up_started', $user, [
                'order' => $order->uuid,
                'amount_cents' => $amountCents,
                'gateway' => $gateway->value,
            ], $account->id);

            return $order;
        });

        $user->notify(new OrderPlaced($order));

        return $order;
    }
}
