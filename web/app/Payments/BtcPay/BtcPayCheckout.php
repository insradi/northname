<?php

namespace App\Payments\BtcPay;

use App\Enums\PaymentGateway;
use App\Enums\PaymentRequestStatus;
use App\Models\Payment;
use App\Models\PaymentRequest;
use App\Notifications\OrderPlaced;
use App\Payments\PaymentSettlement;
use App\Payments\Settlement;
use App\Support\Brand;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Illuminate\Support\Facades\DB;
use LogicException;
use Throwable;

/**
 * Paying a payment request with bitcoin through BTCPay Server (P33).
 *
 * start() creates a BTCPay invoice in euros for what is still due (the rate is fixed for the invoice's lifetime) and
 * returns BTCPay's checkout page. sync() is the only way money is recorded: it reads the invoice back from BTCPay,
 * whatever triggered it (webhook or return page), and records what has been paid and confirmed beyond what was
 * recorded for that invoice before. So payments that trickle in (underpaid, then topped up, or paid late) all count
 * once, and PaymentSettlement decides whether they pay the order or go to credit.
 */
class BtcPayCheckout
{
    public function __construct(
        private readonly BtcPayApi $api,
        private readonly PaymentSettlement $settlement,
    ) {}

    /**
     * @return string BTCPay's checkout page for the invoice
     */
    public function start(PaymentRequest $request, string $redirectUrl, string $locale): string
    {
        if ($request->gateway !== PaymentGateway::Btcpay || $request->status !== PaymentRequestStatus::Open) {
            throw new LogicException("Payment request {$request->uuid} is not an open BTCPay request.");
        }

        $due = $this->settlement->remainingCents($request);
        $existing = $this->reusableInvoice($request, $due);

        if ($existing !== null) {
            return $existing;
        }

        $order = $request->order;
        $number = $order === null ? strtoupper(substr((string) $request->uuid, -8)) : OrderPlaced::number($order);

        $invoice = $this->api->createInvoice([
            'amount' => sprintf('%d.%02d', intdiv($due, 100), $due % 100),
            'currency' => 'EUR',
            'metadata' => [
                'orderId' => 'NN-'.$number,
                'paymentRequestId' => (string) $request->uuid,
                'itemDesc' => Brand::name().' order '.$number,
            ],
            'checkout' => [
                'redirectURL' => $redirectUrl,
                'redirectAutomatically' => true,
                'defaultLanguage' => match ($locale) {
                    'fi' => 'fi-FI',
                    'sv' => 'sv',
                    default => 'en',
                },
            ],
        ]);

        $invoiceId = $invoice['id'] ?? null;
        $link = $invoice['checkoutLink'] ?? null;

        if (! is_string($invoiceId) || ! is_string($link)) {
            throw new BtcPayError('BTCPay created no invoice to pay.');
        }

        $request->update(['reference' => $invoiceId]);

        return $link;
    }

    /**
     * Reads an invoice from BTCPay and records what has been paid for it since the last look.
     */
    public function sync(string $invoiceId): BtcPayInvoiceState
    {
        $invoice = $this->api->invoice($invoiceId);

        if (($invoice['storeId'] ?? null) !== $this->api->storeId()) {
            throw new LogicException("BTCPay invoice {$invoiceId} belongs to another store.");
        }

        $status = is_string($invoice['status'] ?? null) ? $invoice['status'] : 'Unknown';
        $additional = is_string($invoice['additionalStatus'] ?? null) ? $invoice['additionalStatus'] : 'None';
        $requestUuid = $invoice['metadata']['paymentRequestId'] ?? null;

        $request = is_string($requestUuid)
            ? PaymentRequest::query()->where('uuid', $requestUuid)->where('gateway', PaymentGateway::Btcpay->value)->first()
            : null;

        if ($request === null) {
            return new BtcPayInvoiceState($status, $additional, null, null);
        }

        $paid = $status === 'Invalid' ? 0 : $this->paidCents($invoiceId, $invoice, $status, $additional);

        $settlement = DB::transaction(function () use ($request, $invoiceId, $paid, $status, $additional): ?Settlement {
            PaymentRequest::query()->whereKey($request->id)->lockForUpdate()->value('id');

            $recorded = (int) Payment::query()
                ->where('gateway', PaymentGateway::Btcpay->value)
                ->where('gateway_reference', 'like', $invoiceId.':%')
                ->sum('amount_cents');

            if ($paid <= $recorded) {
                return null;
            }

            return $this->settlement->receive($request, $paid - $recorded, $invoiceId.':'.$paid, null, [
                'invoice_id' => $invoiceId,
                'status' => $status,
                'additional_status' => $additional,
                'paid_cents' => $paid,
            ]);
        });

        return new BtcPayInvoiceState($status, $additional, $request, $settlement);
    }

    /**
     * Euros paid and confirmed for an invoice. A settled invoice counts at its own amount (the rate was fixed); when
     * it was overpaid or isn't settled, the confirmed payments are converted at the invoice's rate, rounded down.
     *
     * @param  array<array-key, mixed>  $invoice
     */
    private function paidCents(string $invoiceId, array $invoice, string $status, string $additional): int
    {
        $amount = $this->cents($invoice['amount'] ?? null);

        if ($status === 'Settled' && $additional !== 'PaidOver') {
            return $amount;
        }

        $confirmed = 0;

        foreach ($this->api->paymentMethods($invoiceId) as $method) {
            if (! is_array($method) || ! is_numeric($method['rate'] ?? null)) {
                continue;
            }

            foreach (is_array($method['payments'] ?? null) ? $method['payments'] : [] as $payment) {
                if (is_array($payment) && ($payment['status'] ?? null) === 'Settled' && is_numeric($payment['value'] ?? null)) {
                    $confirmed += BigDecimal::of((string) $payment['value'])
                        ->multipliedBy((string) $method['rate'])
                        ->multipliedBy(100)
                        ->toScale(0, RoundingMode::Down)
                        ->toInt();
                }
            }
        }

        return $status === 'Settled' ? max($amount, $confirmed) : $confirmed;
    }

    private function cents(mixed $value): int
    {
        if (! is_numeric($value)) {
            return 0;
        }

        return BigDecimal::of((string) $value)->multipliedBy(100)->toScale(0, RoundingMode::Down)->toInt();
    }

    /**
     * The request's current invoice, if it is still waiting for exactly what is due: a customer who clicks "pay"
     * twice gets the same invoice, not a second one.
     */
    private function reusableInvoice(PaymentRequest $request, int $due): ?string
    {
        if (! is_string($request->reference) || $request->reference === '') {
            return null;
        }

        try {
            $invoice = $this->api->invoice($request->reference);
        } catch (Throwable) {
            return null;
        }

        $expires = $invoice['expirationTime'] ?? null;

        return ($invoice['status'] ?? null) === 'New'
            && $this->cents($invoice['amount'] ?? null) === $due
            && is_numeric($expires) && (int) $expires > now()->addMinutes(5)->getTimestamp()
            && is_string($invoice['checkoutLink'] ?? null)
                ? $invoice['checkoutLink']
                : null;
    }
}
