<?php

namespace App\Registry\Ovh;

use App\Models\User;
use App\Registry\RegistryError;
use App\Settings\Groups\RegistrySettings;
use App\Support\Audit;
use App\Support\Localization\LocaleFormat;
use Carbon\CarbonImmutable;
use Filament\Notifications\Notification;

/**
 * Can the OVH account still pay for an order (P28)? OVH charges a registration to the account straight away, either
 * against prepaid credit or a registered payment method, so an account with neither silently stops every order.
 *
 * Checked daily, like Dynadot's prepaid balance.
 */
class OvhBalance
{
    public function __construct(
        private readonly OvhApi $api,
        private readonly RegistrySettings $settings,
    ) {}

    /**
     * @return array{balance_cents: int|null, payment_methods: int|null, expires_on: string|null, low: bool, checked: bool, problem: string|null}
     */
    public function check(): array
    {
        if (! $this->api->isConfigured()) {
            return ['balance_cents' => null, 'payment_methods' => null, 'expires_on' => null, 'low' => false, 'checked' => false, 'problem' => null];
        }

        $balance = $this->balanceCents();
        [$methods, $expiresOn, $problem] = $this->paymentMethods();
        $limit = $this->settings->ovhLowBalanceCents();

        // **Only complain about what is actually known.** A question OVH would not answer is reported as a question
        // that could not be answered, never as "there is no way to pay" — that mistake once sent somebody looking for a card
        // that was there all along (2026-09-24).
        $low = $methods === 0 && ($balance === null || $balance < $limit);

        if ($low || $problem !== null) {
            $this->warn($balance, $limit, $problem);
        } elseif ($expiresOn !== null && CarbonImmutable::parse($expiresOn)->isBefore(now()->addDays(30))) {
            $this->warnExpiring($expiresOn);
        }

        return [
            'balance_cents' => $balance,
            'payment_methods' => $methods,
            'expires_on' => $expiresOn,
            'low' => $low,
            'checked' => true,
            'problem' => $problem,
        ];
    }

    private function balanceCents(): ?int
    {
        try {
            $accounts = $this->api->get('/me/ovhAccount');
        } catch (RegistryError) {
            return null; // Not every account has prepaid credit; that is not a problem in itself.
        }

        $total = null;

        foreach ($accounts as $id) {
            if (! is_scalar($id)) {
                continue;
            }

            try {
                $account = $this->api->get('/me/ovhAccount/'.rawurlencode((string) $id));
            } catch (RegistryError) {
                continue;
            }

            $value = $account['balance']['value'] ?? null;

            if (is_numeric($value)) {
                $total = ($total ?? 0) + (int) round(((float) $value) * 100);
            }
        }

        return $total;
    }

    /**
     * How many payment methods OVH will accept, and when the first of them expires.
     *
     * The list is read unfiltered and each method's own `status` is checked, rather than asking OVH to filter:
     * its `status` parameter only takes upper-case values and answers "isn't formatted correctly" otherwise, which
     * is easy to mistake for an empty list.
     *
     * @return array{0: int|null, 1: string|null, 2: string|null} Count (null = could not ask), soonest expiry, problem
     */
    private function paymentMethods(): array
    {
        try {
            $ids = $this->api->get('/me/payment/method');
        } catch (RegistryError $error) {
            return [null, null, $error->getMessage()];
        }

        $valid = 0;
        $expiry = null;

        foreach ($ids as $id) {
            if (! is_scalar($id)) {
                continue;
            }

            try {
                $method = $this->api->get('/me/payment/method/'.rawurlencode((string) $id));
            } catch (RegistryError $error) {
                return [null, null, $error->getMessage()];
            }

            if (mb_strtoupper((string) ($method['status'] ?? '')) !== 'VALID') {
                continue;
            }

            $valid++;
            $expires = $method['expirationDate'] ?? null;

            if (is_string($expires) && ($expiry === null || $expires < $expiry)) {
                $expiry = $expires;
            }
        }

        return [$valid, $expiry === null ? null : CarbonImmutable::parse($expiry)->toDateString(), null];
    }

    private function warn(?int $balance, int $limit, ?string $problem): void
    {
        Audit::record('ovh.low_balance', null, [
            'balance_cents' => $balance,
            'limit_cents' => $limit,
            'problem' => $problem,
        ]);

        $this->tellStaff(
            $problem === null ? 'OVH cannot pay for orders' : 'OVH’s payment methods could not be checked',
            $problem ?? sprintf(
                'The OVH account has no valid payment method and %s. Add a payment method or top the account up, or .ovh registrations will fail.',
                $balance === null ? 'no prepaid credit' : 'only '.LocaleFormat::money($balance, 'EUR', 'en'),
            ),
        );
    }

    private function warnExpiring(string $expiresOn): void
    {
        Audit::record('ovh.payment_method_expiring', null, ['expires_on' => $expiresOn]);

        $this->tellStaff(
            'The OVH payment method is about to expire',
            sprintf('OVH\'s payment method expires on %s. Replace it before then, or registrations will start failing.', $expiresOn),
        );
    }

    private function tellStaff(string $title, string $body): void
    {
        $staff = User::query()->where('is_staff', true)->get();

        if ($staff->isEmpty()) {
            return;
        }

        Notification::make()->danger()->title($title)->body($body)->sendToDatabase($staff);
    }
}
