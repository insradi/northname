<?php

namespace App\Promotions;

use App\Enums\PromoCodeState;
use App\Models\Account;
use App\Models\PromoCode;
use App\Privacy\IpAddress;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Promo codes as customers type them (P71).
 */
class PromoCodes
{
    /** In one cart or order. More would only be somebody trying. */
    public const MOST = 5;

    /**
     * The code somebody typed, if it can be used now, by this account if one is known yet. Whether it takes anything off depends
     * on what is ordered (Discounts).
     *
     * @throws PromoProblem
     */
    public function find(string $typed, ?Account $account = null): PromoCode
    {
        $tidy = PromoCode::tidy($typed);

        if ($tidy === '') {
            throw new PromoProblem(__('Write the code first.'));
        }

        $code = mb_strlen($tidy) > 40 ? null : PromoCode::query()->where('code', $tidy)->first();

        // One that staff have switched off is nobody's business.
        if ($code === null || $code->state() === PromoCodeState::Off) {
            throw new PromoProblem(__('We don’t know the code :code. Look at how it is written.', ['code' => mb_substr($tidy, 0, 40)]));
        }

        $problem = PromoTexts::closed($code, $account);

        return $problem === null ? $code : throw new PromoProblem($problem);
    }

    /**
     * What stands in a field for codes, one or several with commas between.
     *
     * @param  iterable<PromoCode>  $kept  Those the domains have on every renewal: one of them is left out instead of refused when it
     *                                     can't be used for anything new
     * @return list<PromoCode>
     *
     * @throws PromoProblem
     */
    public function all(string $typed, ?Account $account = null, iterable $kept = []): array
    {
        $codes = [];

        foreach (self::split($typed) as $part) {
            try {
                $code = $this->find($part, $account);
                $codes[$code->id] = $code;
            } catch (PromoProblem $problem) {
                foreach ($kept as $code) {
                    if ($code->code === $part) {
                        continue 2;
                    }
                }

                throw $problem;
            }
        }

        if (count($codes) > self::MOST) {
            throw new PromoProblem(__('Use at most :count codes for an order.', ['count' => self::MOST]));
        }

        return array_values($codes);
    }

    /**
     * @return list<string> As codes are written
     */
    public static function split(string $typed): array
    {
        return array_values(array_unique(array_filter(array_map(PromoCode::tidy(...), preg_split('/[,;]/', $typed) ?: []), fn (string $part): bool => $part !== '')));
    }

    /**
     * Codes can be guessed, so an address gets only so many tries.
     *
     * @throws PromoProblem
     */
    public static function countTry(?string $ip): void
    {
        $key = 'promo-code:'.IpAddress::subscriber((string) $ip);

        if (RateLimiter::tooManyAttempts($key, config()->integer('northname.promotions.tries_per_minute'))) {
            throw new PromoProblem(__('Too many wrong tries. Wait a minute, then try again.'));
        }

        RateLimiter::hit($key);
    }
}
