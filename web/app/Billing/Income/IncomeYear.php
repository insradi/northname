<?php

namespace App\Billing\Income;

use App\Enums\PaymentGateway;
use App\Enums\RegistryBackend;
use App\Support\Localization\LocaleFormat;
use Carbon\CarbonImmutable;

/**
 * A calendar year's income summary (P54), month by month, with everything the accountant needs to place the figures:
 * the money that came in, the account credit customers were holding, and what is deliberately not in the sums yet.
 * Built by IncomeReport, shown on Admin → Billing → Income, and exported as CSV and PDF.
 */
final readonly class IncomeYear
{
    /** A sold item whose ending has no registry backend (none should exist). */
    public const OTHER = 'other';

    /** Who the wholesale cost was paid to, keyed by the ending's registry backend. */
    public const REGISTRIES = [
        RegistryBackend::FiEpp->value => 'Traficom (.fi)',
        RegistryBackend::AxManual->value => '.ax registry',
        RegistryBackend::Dynadot->value => 'Dynadot',
        RegistryBackend::Ovh->value => 'OVH',
        self::OTHER => 'Other',
    ];

    /** The ways money reaches Northname. Paying from account credit moves no money, so it isn't one of them. */
    public const METHODS = [
        PaymentGateway::PayPal->value => 'PayPal',
        PaymentGateway::Btcpay->value => 'BTCPay (bitcoin)',
        PaymentGateway::BankTransfer->value => 'Bank transfer',
        PaymentGateway::Demo->value => 'Test payment (demo)',
    ];

    /**
     * @param  list<IncomeMonth>  $months  January to December
     * @param  array<string, int>  $receivedByMethod  Gateway => money received, in the order of METHODS
     */
    public function __construct(
        public int $year,
        public CarbonImmutable $from,
        public CarbonImmutable $until,
        public bool $complete,
        public array $months,
        public array $receivedByMethod,
        public int $creditHeldAtStartCents,
        public int $creditHeldAtEndCents,
        public int $pendingRefunds,
        public int $pendingRefundsCents,
        public int $chargebacks,
        public int $chargebacksCents,
        public int $inProgress,
        public int $inProgressSalesCents,
        public int $inProgressCostCents,
        public int $missingCosts,
        public int $vatCents,
        public int $thresholdCents,
        public int $discountsCents = 0,
        public int $bonusCents = 0,
    ) {}

    /**
     * "1 January to 31 December 2026", or up to today while the year is still running.
     */
    public function period(): string
    {
        return $this->from->format('j F').' to '.$this->until->format('j F Y');
    }

    public function salesCents(): int
    {
        return array_sum(array_map(fn (IncomeMonth $month): int => $month->salesCents, $this->months));
    }

    public function refundsCents(): int
    {
        return array_sum(array_map(fn (IncomeMonth $month): int => $month->refundsCents, $this->months));
    }

    public function netSalesCents(): int
    {
        return $this->salesCents() - $this->refundsCents();
    }

    public function costCents(): int
    {
        return array_sum(array_map(fn (IncomeMonth $month): int => $month->costCents(), $this->months));
    }

    public function marginCents(): int
    {
        return $this->netSalesCents() - $this->costCents();
    }

    /**
     * The year's wholesale cost per registry, every registry listed; "Other" only when something landed there.
     *
     * @return array<string, int>
     */
    public function costByRegistry(): array
    {
        $totals = [];

        foreach (array_keys(self::REGISTRIES) as $registry) {
            $totals[$registry] = array_sum(array_map(fn (IncomeMonth $month): int => $month->costByRegistry[$registry] ?? 0, $this->months));
        }

        if ($totals[self::OTHER] === 0) {
            unset($totals[self::OTHER]);
        }

        return $totals;
    }

    public function receivedCents(): int
    {
        return array_sum($this->receivedByMethod);
    }

    /**
     * Sales less refunds as a whole percentage of the VAT registration threshold in Settings → Billing.
     */
    public function thresholdPercent(): int
    {
        return $this->thresholdCents > 0 ? intdiv(max(0, $this->netSalesCents()) * 100, $this->thresholdCents) : 0;
    }

    /**
     * What is known but deliberately not in the sums, one sentence each. Empty when there is nothing to say.
     *
     * @return list<string>
     */
    public function notes(): array
    {
        $notes = [];

        if ($this->pendingRefunds > 0) {
            $notes[] = sprintf(
                '%d refund(s) worth %s are decided but not completed (a bank transfer not yet made, or a bitcoin refund not yet claimed). They are not subtracted.',
                $this->pendingRefunds,
                $this->money($this->pendingRefundsCents),
            );
        }

        if ($this->chargebacks > 0) {
            $notes[] = sprintf(
                '%d payment(s) worth %s were taken back by the payer (chargebacks). They are not subtracted: the domains were delivered.',
                $this->chargebacks,
                $this->money($this->chargebacksCents),
            );
        }

        if ($this->inProgress > 0) {
            $notes[] = sprintf(
                '%d paid item(s) worth %s are still being delivered. They are in the sales, but their cost of %s is not in the wholesale cost yet.',
                $this->inProgress,
                $this->money($this->inProgressSalesCents),
                $this->money($this->inProgressCostCents),
            );
        }

        if ($this->discountsCents > 0) {
            $notes[] = sprintf('Promo codes took %s off the price. The sales are what customers paid after that.', $this->money($this->discountsCents));
        }

        if ($this->bonusCents !== 0) {
            $notes[] = sprintf(
                'Customers were given %s of account credit for invitations. It is in the credit they hold until they spend it, and orders paid with it are in the sales although nobody paid that part.',
                $this->money($this->bonusCents),
            );
        }

        if ($this->missingCosts > 0) {
            $notes[] = sprintf(
                '%d delivered item(s) have no cost recorded at checkout, so their cost is missing from the wholesale cost.',
                $this->missingCosts,
            );
        }

        return $notes;
    }

    private function money(int $cents): string
    {
        return LocaleFormat::money($cents, 'EUR', 'en');
    }
}
