<?php

namespace App\Livewire\Storefront;

use App\Storefront\CartManager;
use App\Support\Localization\Locales;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Component;

class CartCounter extends Component
{
    #[Locked]
    public string $locale = 'en';

    public int $count = 0;

    public function mount(?string $locale = null): void
    {
        $this->locale = Locales::supportedOrNull($locale) ?? app()->getLocale();
        Locales::apply($this->locale);
        $this->refreshCount();
    }

    public function hydrate(): void
    {
        Locales::apply($this->locale);
    }

    #[On('cart-updated')]
    public function refreshCount(): void
    {
        $this->count = app(CartManager::class)->count();
    }

    public function render(): View
    {
        return view('livewire.storefront.cart-counter');
    }
}
