<?php

namespace App\Payments\Gateways;

use App\Enums\PaymentGateway;
use App\Models\Account;
use App\Models\PaymentRequest;
use App\Payments\Contracts\Gateway;
use App\Payments\PaymentInstructions;
use App\Payments\PaymentSettlement;
use App\Payments\RfReference;
use App\Settings\Groups\PaymentSettings;
use App\Support\Localization\LocaleFormat;
use Carbon\CarbonInterface;

/**
 * Bank transfer with an RF creditor reference (P31). The customer pays from their own bank; staff record what arrived
 * (Admin → Billing → Payment requests → "Record bank payment") until the bank statement import (P36) does it.
 */
class BankTransferGateway implements Gateway
{
    /** Added to the payment request ID, so every reference has at least seven digits. */
    public const REFERENCE_BASE = 100000;

    public function __construct(
        private readonly PaymentSettings $settings,
        private readonly PaymentSettlement $settlement,
    ) {}

    public function key(): PaymentGateway
    {
        return PaymentGateway::BankTransfer;
    }

    public function isAvailable(?Account $account = null, int $amountCents = 0): bool
    {
        return $this->settings->missingRequired(PaymentSettings::BANK) === [];
    }

    public function canTopUp(): bool
    {
        return true;
    }

    public function paymentHours(): int
    {
        return $this->settings->bankPaymentTermDays() * 24;
    }

    public function prepare(PaymentRequest $request): void
    {
        $request->update(['reference' => RfReference::forNumber(self::REFERENCE_BASE + $request->id)]);
    }

    public function instructions(PaymentRequest $request): PaymentInstructions
    {
        $expires = $request->getAttribute('expires_at');

        $details = [
            __('Recipient') => $this->settings->bankAccountName(),
            __('IBAN') => implode(' ', str_split(strtoupper(str_replace(' ', '', $this->settings->bankIban())), 4)),
            __('BIC') => $this->settings->bankBic(),
        ];

        if (filled($this->settings->bankName())) {
            $details[__('Bank')] = (string) $this->settings->bankName();
        }

        $details[__('Reference')] = RfReference::format((string) $request->reference);
        $details[__('Amount')] = LocaleFormat::money($this->settlement->remainingCents($request));

        if ($expires instanceof CarbonInterface) {
            $details[__('Due date')] = LocaleFormat::date($expires);
        }

        return new PaymentInstructions(
            __('Pay by bank transfer. Use the reference exactly as shown, not a message, so we can match your payment.'),
            $details,
        );
    }
}
