<?php

namespace App\Privacy\Rules;

use App\Models\Cart;
use App\Privacy\Period;
use App\Privacy\RetentionRule;
use Carbon\CarbonImmutable;

/**
 * A cart nobody has touched for a while is abandoned: its items and their price snapshots go with it.
 */
final class Carts implements RetentionRule
{
    public function key(): string
    {
        return 'carts';
    }

    public function data(): string
    {
        return __('What you put in your cart');
    }

    public function period(): string
    {
        return __(':period after its last change', ['period' => Period::days($this->days())]);
    }

    public function reason(): string
    {
        return __('A cart nobody has touched for that long is abandoned, and its prices would be out of date.');
    }

    public function apply(CarbonImmutable $now): int
    {
        $before = $now->subDays($this->days());

        return Cart::query()
            ->where('updated_at', '<', $before)
            ->whereDoesntHave('items', fn ($query) => $query->where('updated_at', '>=', $before))
            ->delete();
    }

    private function days(): int
    {
        return config()->integer('northname.retention.cart_days');
    }
}
