<?php

namespace App\Payments;

use App\Enums\PaymentGateway;
use App\Enums\PaymentStatus;
use App\Enums\ReconciliationStatus;
use App\Models\Payment;
use App\Models\ReconciliationRun;
use App\Models\User;
use App\Payments\BtcPay\BtcPayApi;
use App\Payments\BtcPay\BtcPayError;
use App\Payments\PayPal\PayPalApi;
use App\Payments\PayPal\PayPalError;
use App\Settings\MissingSettingException;
use App\Support\Audit;
use App\Support\Localization\LocaleFormat;
use Carbon\CarbonImmutable;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\DB;

/**
 * The daily check that what a gateway says happened is what Northname recorded (P36).
 *
 * For each gateway, a day's transactions are read from the gateway itself and compared with the `payments` rows for
 * that day. Three things can be wrong, and all three matter: a payment the gateway has and Northname does not (a
 * webhook that never arrived), one Northname has and the gateway does not, and the same reference for a different
 * amount. Staff are told; nothing is corrected automatically, because guessing at money is worse than asking.
 *
 * A gateway that can't be asked — no credentials, no Transaction Search permission, unreachable — is recorded as
 * `failed` with the reason, never as balanced.
 */
class Reconciliation
{
    public function __construct(
        private readonly PayPalApi $payPal,
        private readonly BtcPayApi $btcPay,
    ) {}

    /**
     * @return list<ReconciliationRun>
     */
    public function run(CarbonImmutable $date, ?PaymentGateway $only = null): array
    {
        $runs = [];

        foreach ([PaymentGateway::PayPal, PaymentGateway::Btcpay] as $gateway) {
            if ($only !== null && $only !== $gateway) {
                continue;
            }

            $runs[] = $this->reconcile($gateway, $date);
        }

        return $runs;
    }

    private function reconcile(PaymentGateway $gateway, CarbonImmutable $date): ReconciliationRun
    {
        try {
            $atGateway = $gateway === PaymentGateway::PayPal ? $this->payPalDay($date) : $this->btcPayDay($date);
        } catch (MissingSettingException|PayPalError|BtcPayError $exception) {
            return $this->store($gateway, $date, ReconciliationStatus::Failed, [], [], $exception->getMessage());
        }

        return $this->store($gateway, $date, ReconciliationStatus::Balanced, $atGateway, $this->recorded($gateway, $date));
    }

    /**
     * Completed sales PayPal reports for the day, by capture ID. Refunds and other negative lines are left out: they
     * are checked against `refunds`, not against `payments`.
     *
     * @return array<string, int>
     */
    private function payPalDay(CarbonImmutable $date): array
    {
        $transactions = $this->payPal->transactions(
            $date->startOfDay()->format('Y-m-d\TH:i:sO'),
            $date->endOfDay()->format('Y-m-d\TH:i:sO'),
        );

        $found = [];

        foreach ($transactions as $transaction) {
            $id = is_string($transaction['transaction_id'] ?? null) ? $transaction['transaction_id'] : null;
            $amount = $transaction['transaction_amount'] ?? null;
            $value = is_array($amount) ? (float) ($amount['value'] ?? 0) : 0.0;
            $currency = is_array($amount) ? (string) ($amount['currency_code'] ?? '') : '';

            // 'S' is a completed transaction; 'D' denied, 'P' pending, 'V' reversed.
            if ($id === null || $value <= 0 || $currency !== 'EUR' || ($transaction['transaction_status'] ?? '') !== 'S') {
                continue;
            }

            $found[$id] = ($found[$id] ?? 0) + (int) round($value * 100);
        }

        return $found;
    }

    /**
     * Settled BTCPay invoices for the day, by invoice ID, at the euro amount the store shows.
     *
     * @return array<string, int>
     */
    private function btcPayDay(CarbonImmutable $date): array
    {
        $invoices = $this->btcPay->invoices($date->startOfDay()->getTimestamp(), $date->endOfDay()->getTimestamp());
        $found = [];

        foreach ($invoices as $invoice) {
            if (! is_array($invoice)) {
                continue;
            }

            $id = is_string($invoice['id'] ?? null) ? $invoice['id'] : null;
            $status = (string) ($invoice['status'] ?? '');

            if ($id === null || $status !== 'Settled' || (string) ($invoice['currency'] ?? '') !== 'EUR') {
                continue;
            }

            $found[$id] = (int) round(((float) ($invoice['amount'] ?? 0)) * 100);
        }

        return $found;
    }

    /**
     * What Northname recorded that day, by the gateway's own reference. BTCPay references carry the running total
     * (`invoiceId:paidCents`), so the parts of one invoice are added back together.
     *
     * @return array<string, int>
     */
    private function recorded(PaymentGateway $gateway, CarbonImmutable $date): array
    {
        $payments = Payment::query()
            ->where('gateway', $gateway->value)
            ->whereIn('status', [PaymentStatus::Completed->value, PaymentStatus::PartiallyRefunded->value, PaymentStatus::Refunded->value])
            ->whereBetween('received_at', [$date->startOfDay(), $date->endOfDay()])
            ->get();

        $recorded = [];

        foreach ($payments as $payment) {
            $reference = (string) $payment->gateway_reference;
            $key = $gateway === PaymentGateway::Btcpay && str_contains($reference, ':')
                ? substr($reference, 0, (int) strpos($reference, ':'))
                : $reference;

            $recorded[$key] = ($recorded[$key] ?? 0) + $payment->amount_cents;
        }

        return $recorded;
    }

    /**
     * @param  array<string, int>  $atGateway
     * @param  array<string, int>  $recorded
     */
    private function store(PaymentGateway $gateway, CarbonImmutable $date, ReconciliationStatus $status, array $atGateway, array $recorded, ?string $message = null): ReconciliationRun
    {
        $differences = [];

        foreach ($atGateway as $reference => $cents) {
            if (! array_key_exists($reference, $recorded)) {
                $differences[] = ['reference' => $reference, 'problem' => 'not_recorded', 'gateway_cents' => $cents, 'recorded_cents' => null];
            } elseif ($recorded[$reference] !== $cents) {
                $differences[] = ['reference' => $reference, 'problem' => 'amount_differs', 'gateway_cents' => $cents, 'recorded_cents' => $recorded[$reference]];
            }
        }

        foreach ($recorded as $reference => $cents) {
            if (! array_key_exists($reference, $atGateway)) {
                $differences[] = ['reference' => $reference, 'problem' => 'not_at_gateway', 'gateway_cents' => null, 'recorded_cents' => $cents];
            }
        }

        if ($status !== ReconciliationStatus::Failed && $differences !== []) {
            $status = ReconciliationStatus::Differences;
        }

        $run = DB::transaction(fn (): ReconciliationRun => ReconciliationRun::query()->updateOrCreate(
            ['gateway' => $gateway->value, 'for_date' => $date->toDateString()],
            [
                'status' => $status,
                'gateway_count' => count($atGateway),
                'gateway_cents' => array_sum($atGateway),
                'recorded_count' => count($recorded),
                'recorded_cents' => array_sum($recorded),
                'differences' => $differences === [] ? null : $differences,
                'message' => $message === null ? null : mb_substr($message, 0, 255),
            ],
        ));

        if ($status !== ReconciliationStatus::Balanced) {
            $this->warnStaff($run);
        }

        return $run;
    }

    private function warnStaff(ReconciliationRun $run): void
    {
        Audit::record('payments.reconciliation', null, [
            'gateway' => $run->gateway->value,
            'date' => $run->for_date->toDateString(),
            'status' => $run->status->value,
            'differences' => count($run->differences ?? []),
            'message' => $run->message,
        ]);

        $staff = User::query()->where('is_staff', true)->get();

        if ($staff->isEmpty()) {
            return;
        }

        $body = $run->status === ReconciliationStatus::Failed
            ? sprintf('%s could not be checked for %s: %s', $run->gateway->getLabel(), $run->for_date->toDateString(), (string) $run->message)
            : sprintf(
                '%s for %s: %d transaction(s) worth %s at the gateway, %d worth %s here, %d difference(s).',
                $run->gateway->getLabel(),
                $run->for_date->toDateString(),
                $run->gateway_count,
                LocaleFormat::money($run->gateway_cents, 'EUR', 'en'),
                $run->recorded_count,
                LocaleFormat::money($run->recorded_cents, 'EUR', 'en'),
                count($run->differences ?? []),
            );

        Notification::make()
            ->danger()
            ->title('Payments do not reconcile')
            ->body($body)
            ->sendToDatabase($staff);
    }
}
