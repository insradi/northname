<?php

namespace App\Storefront;

use App\ClientArea\CurrentAccount;
use App\Enums\OrderItemType;
use App\Models\Account;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\PromoCode;
use App\Models\Tld;
use App\Models\User;
use App\Promotions\PromoCodes;
use App\Promotions\PromoProblem;
use Illuminate\Support\Facades\Auth;
use LogicException;
use SensitiveParameter;

/**
 * The visitor's cart: stored in the database, found through the session for guests and through the account for
 * signed-in customers. A guest cart moves into the account at sign-in (MergeGuestCart).
 */
class CartManager
{
    public const SESSION_KEY = 'cart_id';

    public function current(bool $create = false): ?Cart
    {
        $account = $this->account();

        if ($account !== null) {
            return $create
                ? Cart::query()->firstOrCreate(['account_id' => $account->id])
                : Cart::query()->where('account_id', $account->id)->first();
        }

        $id = session(self::SESSION_KEY);
        $cart = is_int($id) ? Cart::query()->whereNull('account_id')->find($id) : null;

        if ($cart === null && $create) {
            $cart = Cart::create([
                'session_id' => session()->getId(),
                'expires_at' => now()->addDays(config()->integer('northname.storefront.guest_cart_days')),
            ]);
            session()->put(self::SESSION_KEY, $cart->id);
        }

        return $cart;
    }

    /**
     * @return list<string>
     */
    public function domains(): array
    {
        $domains = [];

        foreach ($this->current()?->items()->pluck('domain_name') ?? [] as $domain) {
            if (is_string($domain)) {
                $domains[] = $domain;
            }
        }

        return $domains;
    }

    public function count(): int
    {
        return $this->current()?->items()->count() ?? 0;
    }

    /**
     * A one-year registration at the price shown right now (kept to detect later price changes).
     */
    public function add(Tld $tld, string $domain, int $priceCents): CartItem
    {
        self::guard($tld, $domain);
        $cart = $this->current(create: true);

        return $cart->items()->firstOrCreate(
            ['domain_name' => $domain, 'type' => OrderItemType::Register->value],
            ['tld_id' => $tld->id, 'years' => 1, 'price_cents' => $priceCents, 'currency' => 'EUR'],
        );
    }

    /**
     * A domain that moves to us from another registrar, with its code (P66). Adding it again takes the newer code.
     *
     * @param  ?int  $years  What the transfer adds to its registration; null where it keeps its expiry date
     */
    public function addTransfer(Tld $tld, string $domain, int $priceCents, ?int $years, #[SensitiveParameter] string $code): CartItem
    {
        self::guard($tld, $domain);

        return $this->current(create: true)->items()->updateOrCreate(
            ['domain_name' => $domain, 'type' => OrderItemType::Transfer->value],
            ['tld_id' => $tld->id, 'years' => $years, 'price_cents' => $priceCents, 'currency' => 'EUR', 'transfer_code' => $code],
        );
    }

    /**
     * A name goes in at its own ending's price, never at another one's.
     */
    private static function guard(Tld $tld, string $domain): void
    {
        if (! $tld->gives($domain)) {
            throw new LogicException("{$domain} is no name under .{$tld->name}.");
        }
    }

    public function remove(string $domain): void
    {
        $this->current()?->items()->where('domain_name', $domain)->delete();
    }

    public function removeItem(int $itemId): void
    {
        $this->current()?->items()->whereKey($itemId)->delete();
    }

    /**
     * A promo code for what is in the cart, and for what comes into it later (P71).
     *
     * @throws PromoProblem
     */
    public function addCode(string $typed): PromoCode
    {
        $code = app(PromoCodes::class)->find($typed, $this->account());
        $codes = $this->current(create: true)->promoCodes();

        if ($codes->count() >= PromoCodes::MOST && ! $codes->whereKey($code->id)->exists()) {
            throw new PromoProblem(__('Use at most :count codes for an order.', ['count' => PromoCodes::MOST]));
        }

        $this->current()?->promoCodes()->syncWithoutDetaching($code);

        return $code;
    }

    public function removeCode(int $codeId): void
    {
        $this->current()?->promoCodes()->detach($codeId);
    }

    /**
     * Moves the guest cart from the session into the customer's account cart, skipping domains already there.
     */
    public function mergeGuestCartInto(User $user): void
    {
        $id = session(self::SESSION_KEY);

        if (! is_int($id)) {
            return;
        }

        session()->forget(self::SESSION_KEY);
        $guest = Cart::query()->whereNull('account_id')->find($id);
        $account = app(CurrentAccount::class)->for($user);

        if ($guest === null || ! $account instanceof Account) {
            return;
        }

        $target = Cart::query()->firstOrCreate(['account_id' => $account->id]);

        foreach ($guest->items as $item) {
            $duplicate = $target->items()
                ->where('domain_name', $item->domain_name)
                ->where('type', $item->type->value)
                ->exists();

            if (! $duplicate) {
                $item->update(['cart_id' => $target->id]);
            }
        }

        $target->promoCodes()->syncWithoutDetaching($guest->promoCodes()->get());
        $guest->items()->delete();
        $guest->delete();
    }

    private function account(): ?Account
    {
        $user = Auth::user();

        if (! $user instanceof User || $user->is_staff) {
            return null;
        }

        // The account the customer is working in (P40): with more than one, the one they switched to.
        return app(CurrentAccount::class)->for($user);
    }
}
