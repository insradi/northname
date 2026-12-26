<?php

namespace App\Promotions;

use App\Enums\PriceAction;
use App\Enums\PromoCodeState;
use App\Models\Account;
use App\Models\PromoCode;
use App\Support\Localization\LocaleFormat;

/**
 * What customers read about a promo code (P71).
 */
final class PromoTexts
{
    /**
     * "20% off the first year".
     */
    public static function gives(PromoCode $code): string
    {
        $off = ['off' => $code->percent_bp === null ? LocaleFormat::money((int) $code->amount_cents) : LocaleFormat::percent($code->percent_bp)];

        return match (true) {
            $code->every_year => __(':off off every year, renewals too', $off),
            // Some transfers come without a year.
            $code->actions === [PriceAction::Transfer->value] => __(':off off', $off),
            default => __(':off off the first year', $off),
        };
    }

    /**
     * "new domains, renewals · .com, .net".
     */
    public static function covers(PromoCode $code): string
    {
        $kinds = array_map(fn (string $action): string => match (PriceAction::from($action)) {
            PriceAction::Transfer => __('domains that move here'),
            PriceAction::Renew => __('renewals'),
            default => __('new domains'),
        }, $code->actions);

        $endings = array_map(fn (string $ending): string => '.'.LocaleFormat::domain($ending), $code->endings ?? []);

        return implode(' · ', array_filter([implode(', ', $kinds), implode(', ', $endings)]));
    }

    /**
     * Why nobody can use the code now, or this account can't any more; null when nothing stands in the way.
     */
    public static function closed(PromoCode $code, ?Account $account = null): ?string
    {
        $name = ['code' => $code->code];

        return match ($code->state()) {
            PromoCodeState::NotYet => __('The code :code can be used from :date.', $name + ['date' => $code->starts_at === null ? '' : LocaleFormat::dateTime($code->starts_at)]),
            PromoCodeState::Ended, PromoCodeState::Off => __('The code :code has ended.', $name),
            PromoCodeState::UsedUp => __('The code :code has been used up.', $name),
            PromoCodeState::Open => $code->left($account) === 0
                ? trans_choice('You have used the code :code already. It is good for :count domain.|You have used the code :code already. It is good for :count domains.', (int) $code->most_uses_each, $name)
                : null,
        };
    }

    /**
     * Why a code in an order takes nothing off.
     *
     * @param  iterable<PricedLine>  $lines  What is ordered
     */
    public static function useless(PromoCode $code, iterable $lines, ?Account $account = null): string
    {
        $closed = self::closed($code, $account);

        if ($closed !== null) {
            return $closed;
        }

        foreach ($lines as $line) {
            if ($code->covers($line->tld->name, $line->action)) {
                return __('It isn’t used: another code takes off more, and the two can’t be combined.');
            }
        }

        return __('It isn’t used, because it is for something else: :what.', ['what' => self::covers($code)]);
    }
}
