<?php

namespace App\Http\Controllers\Concerns;

use App\Models\Account;
use App\Models\Domain;
use App\Models\PromoCode;
use App\Promotions\PromoCodes;
use App\Promotions\PromoProblem;
use Illuminate\Http\Request;

/**
 * A promo code for renewals (P71). It stands in the address of the page (`?code=SPRING`), which then shows the prices with it, and
 * goes with the order in a hidden field: nobody orders before they have seen what it does.
 */
trait ReadsPromoCodes
{
    /**
     * @param  iterable<Domain>  $domains  Those to be renewed. A code that one of them keeps is no mistake, whatever became of it
     * @return array{typed: string, codes: list<PromoCode>, kept: list<PromoCode>, problem: ?string}
     */
    protected function promo(Request $request, Account $account, iterable $domains): array
    {
        $typed = $request->input('code');
        $typed = is_string($typed) ? mb_substr(trim($typed), 0, 100) : '';
        $nothing = ['typed' => $typed, 'codes' => [], 'kept' => [], 'problem' => null];

        if ($typed === '') {
            return $nothing;
        }

        $ids = [];

        foreach ($domains as $domain) {
            $ids[] = $domain->id;
        }

        $kept = PromoCode::query()->whereHas('domains', fn ($domain) => $domain->whereIn('domains.id', $ids))->get();

        try {
            PromoCodes::countTry($request->ip());
            $codes = app(PromoCodes::class)->all($typed, $account, $kept);
        } catch (PromoProblem $problem) {
            return ['problem' => $problem->getMessage()] + $nothing;
        }

        return [
            'codes' => $codes,
            // Those the domain has anyway, though nobody can use them for anything new.
            'kept' => array_values($kept->filter(fn (PromoCode $code): bool => in_array($code->code, PromoCodes::split($typed), true) && ! in_array($code->id, array_column($codes, 'id'), true))->all()),
        ] + $nothing;
    }
}
