<?php

namespace App\Livewire\Concerns;

use App\Promotions\PromoCodes;
use App\Promotions\PromoProblem;
use App\Storefront\CartManager;

/**
 * The field for promo codes in the cart and at checkout (P71, livewire/partials/promo-codes). The codes themselves are in the
 * cart, so what is typed in one place shows in the other.
 */
trait TakesPromoCodes
{
    public string $promoCode = '';

    public ?string $promoProblem = null;

    public function addCode(): void
    {
        $this->promoProblem = null;

        try {
            PromoCodes::countTry(request()->ip());
            app(CartManager::class)->addCode($this->promoCode);
            $this->promoCode = '';
        } catch (PromoProblem $problem) {
            $this->promoProblem = $problem->getMessage();
        }
    }

    public function removeCode(int $codeId): void
    {
        $this->promoProblem = null;
        app(CartManager::class)->removeCode($codeId);
    }
}
