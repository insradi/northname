<?php

namespace App\Billing\Contracts;

use App\Models\Order;
use App\Models\Payment;
use App\Models\Refund;

interface IssuesInvoices
{
    /**
     * Issue the invoice for an order that has just been paid. Called inside the transaction that marks it paid,
     * before registration starts; invoice numbers exist only for paid orders.
     */
    public function issueFor(Order $order, Payment $payment): void;

    /**
     * Issue the credit note for money paid back to the customer's payment method (a refund to account credit is
     * not a credit note: the money stays with Northname until it is spent or withdrawn).
     */
    public function creditNoteFor(Refund $refund): void;
}
