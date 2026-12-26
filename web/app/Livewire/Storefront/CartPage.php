<?php

namespace App\Livewire\Storefront;

use App\ClientArea\CurrentAccount;
use App\Livewire\Concerns\TakesPromoCodes;
use App\Models\User;
use App\Storefront\CartManager;
use App\Storefront\CartRows;
use App\Support\Localization\Locales;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * The cart with today's prices and the customer's promo codes; "Check out" leads to CheckoutPage (P30).
 */
class CartPage extends Component
{
    use TakesPromoCodes;

    #[Locked]
    public string $locale = 'en';

    public function mount(?string $locale = null): void
    {
        $this->locale = Locales::supportedOrNull($locale) ?? app()->getLocale();
        Locales::apply($this->locale);
    }

    public function hydrate(): void
    {
        Locales::apply($this->locale);
    }

    public function remove(int $itemId): void
    {
        app(CartManager::class)->removeItem($itemId);
        $this->dispatch('cart-updated');
    }

    public function render(CartRows $rows): View
    {
        $cart = app(CartManager::class)->current();
        $user = auth()->user();
        $account = $user instanceof User && ! $user->is_staff ? app(CurrentAccount::class)->for($user) : null;
        $lines = $rows->lines($cart, $account);

        return view('livewire.storefront.cart-page', [
            'rows' => $rows->rows($lines),
            'total' => array_sum(array_map(fn (array $line): int => $line['quote'] === null ? 0 : $line['quote']->priceCents, $lines)),
            'codes' => $rows->codes($cart, $lines, $account),
        ]);
    }
}
