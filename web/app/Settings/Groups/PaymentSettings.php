<?php

namespace App\Settings\Groups;

use App\Payments\Bank\ValidIban;
use App\Settings\SettingDefinition;
use App\Settings\SettingsGroup;
use App\Settings\SettingType;

class PaymentSettings extends SettingsGroup
{
    public const PAYPAL = 'PayPal';

    public const BTCPAY = 'BTCPay Server';

    public const BANK = 'Bank transfer';

    public static function key(): string
    {
        return 'payments';
    }

    public static function label(): string
    {
        return __('Payments');
    }

    public static function definitions(): array
    {
        return [
            new SettingDefinition('paypal_client_id', __('Client ID'), SettingType::Text, self::PAYPAL, required: true),
            new SettingDefinition('paypal_client_secret', __('Client secret'), SettingType::Secret, self::PAYPAL, required: true),
            new SettingDefinition('paypal_webhook_id', __('Webhook ID'), SettingType::Text, self::PAYPAL, help: __('In the PayPal app, add a webhook for this site’s /payments/webhooks/paypal with the events PAYMENT.CAPTURE.COMPLETED, PAYMENT.CAPTURE.REFUNDED, PAYMENT.CAPTURE.REVERSED, PAYMENT.CAPTURE.DENIED and CUSTOMER.DISPUTE.CREATED, then paste its ID here. Payments work without it, but refunds made in PayPal and chargebacks are only noticed with it.')),
            new SettingDefinition('paypal_sandbox', __('Use the PayPal sandbox'), SettingType::Boolean, self::PAYPAL, default: true, isSandboxSwitch: true),

            new SettingDefinition('btcpay_url', __('Server URL'), SettingType::Url, self::BTCPAY, required: true, rules: ['url:https']),
            new SettingDefinition('btcpay_store_id', __('Store ID'), SettingType::Text, self::BTCPAY, required: true),
            new SettingDefinition('btcpay_api_key', __('API key'), SettingType::Secret, self::BTCPAY, required: true),
            new SettingDefinition('btcpay_webhook_secret', __('Webhook secret'), SettingType::Secret, self::BTCPAY, required: true),

            new SettingDefinition('bank_account_name', __('Account holder'), SettingType::Text, self::BANK, required: true),
            new SettingDefinition('bank_iban', __('IBAN'), SettingType::Text, self::BANK, required: true, rules: ['regex:/^[A-Z]{2}\d{2}[A-Z0-9 ]{10,32}$/', new ValidIban]),
            new SettingDefinition('bank_bic', __('BIC'), SettingType::Text, self::BANK, required: true, rules: ['regex:/^[A-Z]{6}[A-Z0-9]{2}([A-Z0-9]{3})?$/']),
            new SettingDefinition('bank_name', __('Bank name'), SettingType::Text, self::BANK),
            new SettingDefinition('bank_payment_term_days', __('Days to pay before an unpaid order is cancelled'), SettingType::Integer, self::BANK, default: 7, rules: ['integer', 'between:1,60']),
        ];
    }

    public function paypalClientId(): string
    {
        return $this->requiredString('paypal_client_id');
    }

    public function paypalClientSecret(): string
    {
        return $this->requiredString('paypal_client_secret');
    }

    public function paypalWebhookId(): string
    {
        return $this->requiredString('paypal_webhook_id');
    }

    public function paypalSandbox(): bool
    {
        return $this->bool('paypal_sandbox');
    }

    public function btcpayUrl(): string
    {
        return $this->requiredString('btcpay_url');
    }

    public function btcpayStoreId(): string
    {
        return $this->requiredString('btcpay_store_id');
    }

    public function btcpayApiKey(): string
    {
        return $this->requiredString('btcpay_api_key');
    }

    public function btcpayWebhookSecret(): string
    {
        return $this->requiredString('btcpay_webhook_secret');
    }

    public function bankAccountName(): string
    {
        return $this->requiredString('bank_account_name');
    }

    public function bankIban(): string
    {
        return $this->requiredString('bank_iban');
    }

    public function bankBic(): string
    {
        return $this->requiredString('bank_bic');
    }

    public function bankName(): ?string
    {
        return $this->string('bank_name');
    }

    public function bankPaymentTermDays(): int
    {
        return $this->int('bank_payment_term_days') ?? 7;
    }
}
