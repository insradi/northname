<?php

namespace App\Filament\Pages\Settings;

use App\Payments\BtcPay\BtcPayApi;
use App\Payments\BtcPay\BtcPayError;
use App\Payments\PayPal\PayPalApi;
use App\Payments\PayPal\PayPalError;
use App\Settings\Groups\PaymentSettings;
use App\Settings\MissingSettingException;
use BackedEnum;
use Filament\Notifications\Notification;
use Filament\Support\Icons\Heroicon;

class ManagePaymentSettings extends SettingsPage
{
    /** What Northname does with the BTCPay API key: invoices, their payments, and refunds as pull payments. */
    private const BTCPAY_PERMISSIONS = [
        'btcpay.store.canviewstoresettings',
        'btcpay.store.cancreateinvoice',
        'btcpay.store.canviewinvoices',
        'btcpay.store.cancreatepullpayments',
    ];

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCreditCard;

    protected static ?int $navigationSort = 2;

    protected static ?string $slug = 'settings/payments';

    protected static function group(): string
    {
        return PaymentSettings::class;
    }

    /**
     * PayPal: signs in with the client ID and secret (a harmless call) and shows the webhook address to register.
     * BTCPay: reads the store and the key's permissions (P33).
     */
    protected function testConnection(): void
    {
        $settings = app(PaymentSettings::class);
        $lines = [];
        $ok = true;

        try {
            app(PayPalApi::class)->accessToken();
            $lines[] = sprintf('PayPal %s: signed in.', $settings->paypalSandbox() ? 'sandbox' : 'live');
        } catch (MissingSettingException|PayPalError $exception) {
            $ok = false;
            $lines[] = 'PayPal: '.$exception->getMessage();
        }

        $lines[] = blank($settings->value('paypal_webhook_id'))
            ? 'PayPal webhook: not set. Register '.route('payments.webhooks.paypal').' in the PayPal app and enter its ID.'
            : 'PayPal webhook: ID set for '.route('payments.webhooks.paypal').'.';

        [$btcpayOk, $btcpayLines] = $this->testBtcPay($settings);
        $ok = $ok && $btcpayOk;
        $lines = [...$lines, ...$btcpayLines];

        $missing = $settings->missingRequired(PaymentSettings::BANK);
        $lines[] = PaymentSettings::BANK.': '.($missing === [] ? 'complete.' : 'missing '.implode(', ', $missing).'.');

        $notification = Notification::make()->title(__('Connection test'))->body(implode(' · ', $lines))->persistent();

        ($ok ? $notification->success() : $notification->warning())->send();
    }

    /**
     * BTCPay: reads the store and the API key's permissions, and shows the webhook URL to register.
     *
     * @return array{0: bool, 1: list<string>}
     */
    private function testBtcPay(PaymentSettings $settings): array
    {
        $webhook = 'BTCPay webhook URL: '.route('payments.webhooks.btcpay').(blank($settings->value('btcpay_webhook_secret')) ? ' (secret not set yet).' : '.');

        try {
            $api = app(BtcPayApi::class);
            $store = $api->store();
            $key = $api->currentKey();
        } catch (MissingSettingException|BtcPayError $exception) {
            return [false, ['BTCPay: '.$exception->getMessage(), $webhook]];
        }

        $granted = array_values(array_filter(is_array($key['permissions'] ?? null) ? $key['permissions'] : [], 'is_string'));
        $missing = [];

        foreach (self::BTCPAY_PERMISSIONS as $permission) {
            $has = false;

            foreach ($granted as $grant) {
                // A grant is either for every store ("btcpay.store.canviewinvoices") or for one ("…:STOREID").
                if ($grant === $permission || $grant === $permission.':'.$api->storeId() || $grant === 'unrestricted') {
                    $has = true;
                }
            }

            if (! $has) {
                $missing[] = $permission;
            }
        }

        return [$missing === [], [
            sprintf('BTCPay: store "%s" reached%s.', is_string($store['name'] ?? null) ? $store['name'] : '?', $missing === [] ? ', API key has every permission needed' : ', but the API key lacks '.implode(', ', $missing)),
            $webhook,
        ]];
    }
}
