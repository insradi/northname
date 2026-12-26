<?php

namespace App\Registry\Ovh;

use App\Registry\Data\Availability;
use App\Registry\RegistryError;
use App\Settings\Groups\RegistrySettings;
use Illuminate\Support\Facades\Cache;

/**
 * OVH's shopping cart (P28): the one route that both answers "is this name free, and what does it cost" and places
 * the order, so the price OVH will actually charge is known before anything is bought.
 *
 * A cart is nothing but a basket with an expiry date; one is kept in the cache for a few minutes and re-made when it
 * has gone. Ordering is deliberately a sequence of small steps — add the item, say who the holder is, accept the
 * conditions, ask for the price, then check out — because each one can fail in a way staff need to see.
 */
class OvhCart
{
    private const CART_KEY = 'ovh:cart-id';

    public function __construct(
        private readonly OvhApi $api,
        private readonly RegistrySettings $settings,
    ) {}

    /**
     * What OVH offers for a name: to register one that is free, to transfer one somebody has. An empty answer is no
     * answer (availability()).
     *
     * @return list<array<array-key, mixed>>
     */
    public function offers(string $domain): array
    {
        $payload = $this->api->get('/order/cart/'.rawurlencode($this->cartId()).'/domain?domain='.rawurlencode($domain));
        $offers = [];

        foreach ($payload as $offer) {
            if (is_array($offer)) {
                $offers[] = $offer;
            }
        }

        return $offers;
    }

    /** The registry phases in which anybody may register a name; anything else is a restricted launch phase. */
    private const OPEN_PHASES = ['ga', 'golive', 'general-availability'];

    /**
     * Availability for the storefront, read from the offer OVH makes for a new registration.
     *
     * OVH may offer nothing at all, as for every free .ovh name since it stopped creating new ones (2026). A name somebody
     * has comes with an offer to transfer it, so silence says neither "free" nor "taken".
     *
     * @param  int|null  $standardCostCents  What the catalogue says a year costs, used to spot a premium name
     */
    public function availability(string $domain, ?int $standardCostCents = null): Availability
    {
        $offers = $this->offers($domain);

        if ($offers === []) {
            return Availability::unknown($domain, "OVH offers neither to register {$domain} nor to transfer it.");
        }

        $offer = self::pick($offers, 'create');

        if ($offer === null) {
            return new Availability($domain, false);
        }

        $phase = mb_strtolower((string) ($offer['phase'] ?? 'ga'));

        return new Availability(
            domain: $domain,
            available: (bool) ($offer['orderable'] ?? false),
            premium: $this->isPremium($offer, $standardCostCents),
            reason: in_array($phase, self::OPEN_PHASES, true) ? null : 'In the '.$phase.' phase at the registry.',
        );
    }

    /**
     * OVH does not label a premium name in the cart; it simply asks more for it. Anything dearer than the catalogue
     * cost by more than the tolerance is treated as premium and is never ordered automatically.
     *
     * @param  array<array-key, mixed>  $offer
     */
    private function isPremium(array $offer, ?int $standardCostCents): bool
    {
        if ($standardCostCents === null || $standardCostCents <= 0) {
            return false;
        }

        $asked = $this->priceCents($offer, 'PRICE');

        return $asked !== null && $asked > $standardCostCents + config()->integer('northname.ovh.price_tolerance_cents');
    }

    /**
     * One of the prices in an offer: `PRICE` is the first period, `RENEW` what it costs afterwards.
     *
     * @param  array<array-key, mixed>  $offer
     */
    public function priceCents(array $offer, string $label): ?int
    {
        foreach ((array) ($offer['prices'] ?? []) as $price) {
            if (is_array($price) && ($price['label'] ?? null) === $label && is_numeric($price['price']['value'] ?? null)) {
                return (int) round(((float) $price['price']['value']) * 100);
            }
        }

        return null;
    }

    /**
     * The offer for one action, `create` for a registration or `transfer` for a transfer in.
     *
     * @return array<array-key, mixed>|null
     */
    public function offerFor(string $domain, string $action): ?array
    {
        return self::pick($this->offers($domain), $action);
    }

    /**
     * @param  list<array<array-key, mixed>>  $offers
     * @return array<array-key, mixed>|null
     */
    private static function pick(array $offers, string $action): ?array
    {
        foreach ($offers as $offer) {
            if (mb_strtolower((string) ($offer['action'] ?? '')) === $action) {
                return $offer;
            }
        }

        return null;
    }

    /**
     * Puts a domain in a fresh cart, configures it and returns the cart and item.
     *
     * @param  array<string, mixed>  $configuration  Configuration label => value (OWNER_CONTACT, DNS, …)
     * @return array{cart_id: string, item_id: int, price_cents: int}
     */
    public function prepare(string $domain, int $years, string $action, array $configuration): array
    {
        $cartId = $this->newCart();

        $item = $this->api->post('/order/cart/'.rawurlencode($cartId).'/domain', array_filter([
            'domain' => $domain,
            'duration' => 'P'.$years.'Y',
            'offerId' => $this->offerId($domain, $action),
            'quantity' => 1,
        ], fn (mixed $value): bool => $value !== null));

        $itemId = $item['itemId'] ?? null;

        if (! is_numeric($itemId)) {
            throw RegistryError::needsHuman('ovh_bad_response', "OVH did not say which cart item {$domain} became.");
        }

        $itemId = (int) $itemId;

        foreach ($configuration as $label => $value) {
            $this->api->post('/order/cart/'.rawurlencode($cartId).'/item/'.$itemId.'/configuration', [
                'label' => $label,
                'value' => $value,
            ]);
        }

        return ['cart_id' => $cartId, 'item_id' => $itemId, 'price_cents' => $this->quote($cartId)];
    }

    /**
     * What OVH would charge for the cart as it stands, without buying anything.
     */
    public function quote(string $cartId): int
    {
        $checkout = $this->api->get('/order/cart/'.rawurlencode($cartId).'/checkout');
        $price = $checkout['prices']['withoutTax']['value'] ?? $checkout['prices']['withTax']['value'] ?? null;

        if (! is_numeric($price)) {
            throw RegistryError::needsHuman('ovh_bad_response', 'OVH did not quote a price for this order.');
        }

        return (int) round(((float) $price) * 100);
    }

    /**
     * Buys the cart and pays for it from the OVH account. Returns the order ID.
     */
    public function checkout(string $cartId): string
    {
        $order = $this->api->post('/order/cart/'.rawurlencode($cartId).'/checkout', [
            'autoPayWithPreferredPaymentMethod' => true,
            'waiveRetractationPeriod' => true,
        ]);

        $orderId = $order['orderId'] ?? null;

        if (! is_numeric($orderId)) {
            throw RegistryError::needsHuman('ovh_bad_response', 'OVH took the order but returned no order number.');
        }

        return (string) (int) $orderId;
    }

    /**
     * The catalogue's cost is what Northname priced the sale on. A quote that differs by more than the tolerance is
     * not bought: staff look at it instead of an unexpected amount leaving the OVH account.
     */
    public function guardPrice(string $domain, int $quotedCents, ?int $expectedCents): void
    {
        if ($expectedCents === null || $expectedCents <= 0) {
            return;
        }

        $tolerance = config()->integer('northname.ovh.price_tolerance_cents');

        if (abs($quotedCents - $expectedCents) <= $tolerance) {
            return;
        }

        throw RegistryError::needsHuman(
            'ovh_price_changed',
            sprintf(
                'OVH quoted %s for %s, but the catalogue cost is %s. Nothing was ordered; check the cost in Admin → Catalogue.',
                number_format($quotedCents / 100, 2).' EUR',
                $domain,
                number_format($expectedCents / 100, 2).' EUR',
            ),
        );
    }

    private function offerId(string $domain, string $action): ?string
    {
        $offer = $this->offerFor($domain, $action);

        if ($offer === null) {
            throw RegistryError::permanent(
                RegistryError::DOMAIN_NOT_AVAILABLE,
                "OVH does not offer {$domain} for {$action}.",
            );
        }

        if ($action === 'create' && ! (bool) ($offer['orderable'] ?? false)) {
            throw RegistryError::permanent(RegistryError::DOMAIN_NOT_AVAILABLE, "{$domain} is not available at OVH.");
        }

        $offerId = $offer['offerId'] ?? null;

        return is_string($offerId) && $offerId !== '' ? $offerId : null;
    }

    /**
     * A cart kept for a few minutes, only ever used for looking at offers.
     */
    private function cartId(): string
    {
        $cached = Cache::get(self::CART_KEY);

        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        $cartId = $this->newCart();
        Cache::put(self::CART_KEY, $cartId, now()->addMinutes(config()->integer('northname.ovh.cart_minutes')));

        return $cartId;
    }

    /**
     * An order always gets its own cart, so nothing left over from a look-up is bought by accident.
     */
    private function newCart(): string
    {
        $minutes = config()->integer('northname.ovh.cart_minutes');

        $cart = $this->api->post('/order/cart', [
            'ovhSubsidiary' => $this->settings->ovhSubsidiary(),
            'expire' => now()->addMinutes($minutes + 5)->toIso8601String(),
        ]);

        $cartId = $cart['cartId'] ?? null;

        if (! is_string($cartId) || $cartId === '') {
            throw RegistryError::retryable('ovh_bad_response', 'OVH did not open a shopping cart.');
        }

        // A cart must be assigned to the account before it can be used.
        $this->api->post('/order/cart/'.rawurlencode($cartId).'/assign');

        return $cartId;
    }
}
