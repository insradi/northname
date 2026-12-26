<?php

namespace App\Listeners;

use App\Models\User;
use App\Storefront\CartManager;
use Illuminate\Auth\Events\Login;

/**
 * A customer who filled a cart before signing in (or registering) keeps it.
 */
class MergeGuestCart
{
    public function __construct(private readonly CartManager $carts) {}

    public function handle(Login $event): void
    {
        if ($event->user instanceof User && ! $event->user->is_staff) {
            $this->carts->mergeGuestCartInto($event->user);
        }
    }
}
