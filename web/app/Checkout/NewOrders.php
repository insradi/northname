<?php

namespace App\Checkout;

use App\Settings\Groups\BillingSettings;

/**
 * Whether the shop takes orders for new domains: registrations, and domains that move here (P56). A shop that closes switches
 * them off first (Settings → Billing), and goes on renewing what its customers have until they have moved.
 */
final class NewOrders
{
    public static function open(): bool
    {
        return app(BillingSettings::class)->takesNewOrders();
    }

    public static function closedText(): string
    {
        return __('We take no orders for new domains at the moment. The domains you have with us are renewed and managed as before.');
    }
}
