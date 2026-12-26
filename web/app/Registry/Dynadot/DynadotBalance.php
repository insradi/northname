<?php

namespace App\Registry\Dynadot;

use App\Filament\Dashboard\DashboardFigures;
use App\Models\User;
use App\Settings\Groups\RegistrySettings;
use App\Support\Audit;
use App\Support\Localization\LocaleFormat;
use Filament\Notifications\Notification;
use Illuminate\Support\Facades\Log;

/**
 * Dynadot pays for registrations from a prepaid balance: when it runs out, every order fails. Checked daily and
 * after a registration fails for lack of funds. Admin-facing, so English only.
 */
class DynadotBalance
{
    public function __construct(
        private readonly DynadotApi $api,
        private readonly RegistrySettings $settings,
    ) {}

    /**
     * @return array{balance_cents: int|null, limit_cents: int, low: bool}
     */
    public function check(): array
    {
        $payload = $this->api->call('get_account_balance');
        $balance = null;

        foreach (is_array($payload['BalanceList'] ?? null) ? $payload['BalanceList'] : [] as $row) {
            if (is_array($row) && ($row['Currency'] ?? null) === 'EUR' && is_numeric($row['Amount'] ?? null)) {
                $balance = (int) round(((float) $row['Amount']) * 100);
            }
        }

        $limit = $this->settings->dynadotLowBalanceCents();
        $low = $balance !== null && $balance < $limit;

        // The admin dashboard shows the last reading (P45); it never asks Dynadot itself.
        DashboardFigures::rememberDynadotBalance($balance, $limit, $low);

        if ($low) {
            $this->warn($balance, $limit);
        }

        return ['balance_cents' => $balance, 'limit_cents' => $limit, 'low' => $low];
    }

    private function warn(int $balance, int $limit): void
    {
        Log::warning('Dynadot account balance is low.', ['balance_cents' => $balance, 'limit_cents' => $limit]);
        Audit::record('registry.dynadot_low_balance', null, ['balance_cents' => $balance, 'limit_cents' => $limit]);

        $staff = User::query()->where('is_staff', true)->get();

        if ($staff->isEmpty()) {
            return;
        }

        Notification::make()
            ->danger()
            ->title('Dynadot balance is running out')
            ->body(sprintf(
                'The Dynadot account has %s left (warning below %s). Registrations and renewals for .com and the other partner endings fail once it reaches zero.',
                LocaleFormat::money($balance, 'EUR', 'en'),
                LocaleFormat::money($limit, 'EUR', 'en'),
            ))
            ->sendToDatabase($staff);
    }
}
