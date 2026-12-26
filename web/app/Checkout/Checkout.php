<?php

namespace App\Checkout;

use App\Billing\InsufficientCredit;
use App\ClientArea\HolderEmails;
use App\Enums\ApiErrorCode;
use App\Enums\ContactType;
use App\Enums\OrderItemStatus;
use App\Enums\OrderItemType;
use App\Enums\OrderStatus;
use App\Enums\PaymentGateway;
use App\Enums\RegistryBackend;
use App\Models\Account;
use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Contact;
use App\Models\Order;
use App\Models\User;
use App\Notifications\OrderPlaced;
use App\Orders\FormerDomain;
use App\Payments\PaymentRequests;
use App\Payments\PaymentSettlement;
use App\Pricing\Quote;
use App\Promotions\Discounts;
use App\Registry\BackendManager;
use App\Registry\Data\Availability;
use App\Storefront\CartRows;
use App\Support\Audit;
use App\Support\Localization\LocaleFormat;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\HtmlString;
use Throwable;

/**
 * Turns a cart into an order and a payment request (P30).
 *
 * Nothing is saved unless everything holds at the moment the customer places the order: the holder's details meet
 * every registry's rules, the terms for each registry are accepted, the prices are still the ones shown, promo codes and all
 * (P71), and the registries confirm once more that every name is free. The order then waits for payment until its payment request
 * expires; paying starts registration (PaymentSettlement, OrderFulfilment). Account credit pays at once.
 */
class Checkout
{
    public function __construct(
        private readonly CartRows $cart,
        private readonly Discounts $discounts,
        private readonly BackendManager $backends,
        private readonly Agreements $agreements,
        private readonly PaymentMethods $methods,
        private readonly ContactRules $rules,
        private readonly PaymentRequests $paymentRequests,
        private readonly PaymentSettlement $settlement,
        private readonly FraudScreening $screening,
    ) {}

    /**
     * What is in a cart, at today's prices less what its promo codes take off.
     *
     * @param  ?Account  $account  Who orders, when the cart itself doesn't say
     * @return list<array{item: CartItem, quote: Quote|null}>
     */
    public function lines(?Cart $cart, ?Account $account = null): array
    {
        return $this->cart->lines($cart, $account);
    }

    /**
     * @param  list<array{item: CartItem, quote: Quote|null}>  $lines
     * @return list<RegistryBackend>
     */
    public function backends(array $lines): array
    {
        $backends = [];

        foreach ($lines as $line) {
            $backend = $line['item']->tld?->backend;

            if ($backend instanceof RegistryBackend && ! in_array($backend, $backends, true)) {
                $backends[] = $backend;
            }
        }

        return $backends;
    }

    /**
     * @param  list<array{item: CartItem, quote: Quote|null}>  $lines
     */
    public function total(array $lines): int
    {
        return array_sum(array_map(fn (array $line): int => (int) $line['quote']?->priceCents, $lines));
    }

    /**
     * @param  list<string>  $accepted  Keys of the agreements the customer ticked
     * @param  ?PaymentGateway  $gateway  Null only for an order that costs nothing
     * @param  ?bool  $hidden  Whether the public record is to hide the holder (P67); null when no domain in the cart leaves it to them
     * @param  ?int  $shownCents  The total the customer has seen. A promo code can end in the minutes between
     *
     * @throws CheckoutProblem
     */
    public function place(Account $account, User $user, Cart $cart, Contact $contact, array $accepted, ?PaymentGateway $gateway, ?string $ip = null, ?bool $hidden = null, ?int $shownCents = null): Order
    {
        if (! NewOrders::open()) {
            throw new CheckoutProblem(NewOrders::closedText(), ApiErrorCode::OrdersClosed);
        }

        $lines = $this->lines($cart, $account);

        if ($lines === []) {
            throw new CheckoutProblem(__('Your cart is empty.'));
        }

        if ($contact->account_id !== $account->id) {
            throw new CheckoutProblem(__('Choose one of your own contacts as the holder.'));
        }

        $backends = $this->backends($lines);
        $this->checkContact($contact, $backends);
        $agreements = $this->checkAgreements($backends, $accepted);
        $total = $this->total($lines);
        $discount = array_sum(array_map(fn (array $line): int => $line['quote']?->discount?->cents() ?? 0, $lines));
        $gateway = $total === 0 ? null : $gateway;

        if ($total !== 0 && ($gateway === null || ! array_key_exists($gateway->value, $this->methods->available($account, $total)))) {
            throw $gateway === PaymentGateway::AccountCredit
                ? new CheckoutProblem(__('Your account credit does not cover this order. Choose another payment method.'), ApiErrorCode::InsufficientCredit)
                : new CheckoutProblem(__('That payment method is not available. Choose another one.'));
        }

        $this->checkPrices($lines);

        if ($shownCents !== null && $shownCents !== $total) {
            throw self::otherTotal();
        }

        $this->checkOwnRecords($lines, $account);
        $this->checkAvailability($lines);

        $hours = $gateway === null ? config()->integer('northname.checkout.payment_hours') : $this->methods->paymentHours($gateway);

        $order = DB::transaction(function () use ($account, $user, $cart, $contact, $lines, $agreements, $gateway, $ip, $hours, $total, $discount, $hidden): Order {
            if (! $this->discounts->claim(array_column($lines, 'quote'), $account)) {
                throw self::otherTotal();
            }

            $order = Order::create([
                'account_id' => $account->id,
                'user_id' => $user->id,
                'contact_id' => $contact->id,
                'whois_privacy' => $hidden,
                'status' => OrderStatus::PendingPayment,
                'currency' => 'EUR',
                'discount_cents' => $discount,
                'subtotal_cents' => $total,
                // Prices are with VAT, where any is charged. The invoice works out how much of them it is (InvoiceIssuer, P35).
                'vat_cents' => 0,
                'total_cents' => $total,
                'placed_at' => now(),
                'expires_at' => now()->addHours($hours),
                // Kept for the screening below, and for the velocity checks on later orders (P47).
                'risk_ip' => $ip,
            ]);

            foreach ($lines as ['item' => $item, 'quote' => $quote]) {
                $ordered = $order->items()->create([
                    'type' => $item->type,
                    'tld_id' => $item->tld_id,
                    'domain_name' => $item->domain_name,
                    // A transfer that adds no time has none.
                    'years' => $item->years ?? ($item->type === OrderItemType::Transfer ? null : 1),
                    'discount_cents' => $quote?->discount?->cents() ?? 0,
                    'amount_cents' => (int) $quote?->priceCents,
                    'cost_cents' => $quote?->costCents,
                    'status' => OrderItemStatus::Pending,
                    'transfer_code' => $item->transfer_code,
                ]);

                if ($quote !== null) {
                    $this->discounts->record($ordered, $quote);
                }
            }

            $this->agreements->record($order, $agreements, $ip);

            $request = $gateway === null ? null : $this->paymentRequests->open($order, $gateway);

            $cart->items()->delete();
            $cart->promoCodes()->detach();

            // Scored now, while the items and the holder are in front of us. It never stops the order being placed:
            // the customer pays as normal, and a flagged order simply waits for a person before anything is
            // registered (P47).
            $this->screening->screen($order, $ip);

            Audit::record('order.placed', $user, [
                'order' => $order->uuid,
                'items' => count($lines),
                'total_cents' => $total,
                'gateway' => $gateway?->value,
                ...$discount === 0 ? [] : ['discount_cents' => $discount],
            ], $account->id);

            if ($request === null) {
                $this->settlement->nothingToPay($order);

                return $order;
            }

            // Credit pays at once, in the same transaction: if the balance was spent meanwhile, nothing is saved.
            if ($gateway === PaymentGateway::AccountCredit) {
                try {
                    $this->settlement->payFromCredit($request, $user);
                } catch (InsufficientCredit) {
                    throw new CheckoutProblem(__('Your account credit does not cover this order. Choose another payment method.'), ApiErrorCode::InsufficientCredit);
                }
            }

            return $order;
        });

        $user->notify(new OrderPlaced($order));

        // A .fi or .ax holder's email must be shown to work (M68 § 3.4, P53).
        app(HolderEmails::class)->checkForOrder($order, $user);

        return $order;
    }

    /**
     * @param  list<RegistryBackend>  $backends
     *
     * @throws CheckoutProblem
     */
    private function checkContact(Contact $contact, array $backends): void
    {
        $registryData = $contact->getAttribute('registry_data');
        $data = is_array($registryData) ? $registryData : [];

        $type = $contact->getAttribute('type');

        $check = $this->rules->check([
            'type' => $type instanceof ContactType ? $type->value : (string) $type,
            'first_name' => $contact->first_name,
            'last_name' => $contact->last_name,
            'organization' => $contact->organization,
            'registration_number' => $contact->registration_number,
            'email' => $contact->email,
            'phone' => $contact->phone,
            'address_line1' => $contact->address_line1,
            'address_line2' => $contact->address_line2,
            'city' => $contact->city,
            'postal_code' => $contact->postal_code,
            'state' => $contact->state,
            'country_code' => $contact->country_code,
            'fi_identity' => $data['fi_identity'] ?? null,
            'fi_birth_date' => $data['fi_birth_date'] ?? null,
            'fi_holder_type' => $data['fi_holder_type'] ?? null,
        ], $backends, $data);

        if ($check['errors'] !== []) {
            throw new CheckoutProblem(__('The holder’s details are not complete for these domains: :problems', ['problems' => implode(' ', $check['errors'])]), ApiErrorCode::HolderIncomplete);
        }
    }

    /**
     * @param  list<RegistryBackend>  $backends
     * @param  list<string>  $accepted
     * @return array<string, array{label: string, url: string, version: string, sentence: HtmlString}>
     *
     * @throws CheckoutProblem
     */
    private function checkAgreements(array $backends, array $accepted): array
    {
        $required = $this->agreements->for($backends);
        $missing = array_diff(array_keys($required), $accepted);

        if ($missing !== []) {
            throw new CheckoutProblem(__('Please accept :terms.', ['terms' => implode(', ', array_map(fn (string $key): string => $required[$key]['label'], $missing))]), ApiErrorCode::AgreementsRequired);
        }

        return $required;
    }

    private static function otherTotal(): CheckoutProblem
    {
        return new CheckoutProblem(__('The total has changed. Check it, and order again.'), ApiErrorCode::PriceChanged);
    }

    /**
     * Prices are the ones on the cart page. When one changed since, the cart shows the new price and the customer
     * places the order again, knowingly.
     *
     * @param  list<array{item: CartItem, quote: Quote|null}>  $lines
     *
     * @throws CheckoutProblem
     */
    private function checkPrices(array $lines): void
    {
        $changed = [];

        foreach ($lines as $line) {
            $name = LocaleFormat::domain((string) $line['item']->domain_name);

            if ($line['quote'] === null
                || ! in_array($line['item']->type, [OrderItemType::Register, OrderItemType::Transfer], true)
                || $line['item']->tld?->gives((string) $line['item']->domain_name) !== true) {
                throw new CheckoutProblem(__(':domain cannot be ordered right now. Remove it from your cart to continue.', ['domain' => $name]), ApiErrorCode::NotForSale, (string) $line['item']->domain_name);
            }

            // The cart keeps the regular price, without promo codes.
            if ($line['quote']->listCents() !== $line['item']->price_cents) {
                $line['item']->update(['price_cents' => $line['quote']->listCents()]);
                $changed[] = $name;
            }
        }

        if ($changed !== []) {
            throw new CheckoutProblem(__('The price of :domains has changed. Check the new total and place the order again.', ['domains' => implode(', ', $changed)]), ApiErrorCode::PriceChanged);
        }
    }

    /**
     * A name that is with us already, or whose record here somebody has to clear away first, would fail once it is paid.
     *
     * @param  list<array{item: CartItem, quote: Quote|null}>  $lines
     *
     * @throws CheckoutProblem
     */
    private function checkOwnRecords(array $lines, Account $account): void
    {
        foreach ($lines as $line) {
            $item = $line['item'];
            $obstacle = FormerDomain::obstacle((string) $item->domain_name, $account->id, $item->type === OrderItemType::Transfer);

            if ($obstacle !== null) {
                $item->delete();

                throw new CheckoutProblem($obstacle.' '.__('It was removed from your cart.'), ApiErrorCode::DomainAlreadyHere, (string) $item->domain_name);
            }
        }
    }

    /**
     * Asks every registry again, bypassing the search cache: a name can go in the minutes between search and order. One that
     * moves to us must be somebody's; that is only asked as far as time allows, because the registry finds it out by itself.
     *
     * @param  list<array{item: CartItem, quote: Quote|null}>  $lines
     *
     * @throws CheckoutProblem
     */
    private function checkAvailability(array $lines): void
    {
        $byBackend = [];

        foreach ($lines as $line) {
            $backend = $line['item']->tld?->backend;

            if ($backend instanceof RegistryBackend) {
                $byBackend[$backend->value][$line['item']->type === OrderItemType::Transfer ? 'transfer' : 'register'][] = $line['item'];
            }
        }

        $deadline = microtime(true) + config()->integer('northname.checkout.availability_seconds');

        foreach ($byBackend as $backend => $kinds) {
            $results = $this->answers(RegistryBackend::from($backend), $kinds['register'] ?? [], $deadline);

            foreach ($kinds['register'] ?? [] as $item) {
                $availability = $results[(string) $item->domain_name] ?? null;

                if ($availability === null || $availability->unknown) {
                    throw new CheckoutProblem(__('We could not confirm with the registry that your domains are still free. Please try again in a moment.'), ApiErrorCode::RegistryUnavailable);
                }

                if (! $availability->available || $availability->premium) {
                    $item->delete();

                    throw new CheckoutProblem(__(':domain is no longer available, so it was removed from your cart.', ['domain' => LocaleFormat::domain((string) $item->domain_name)]), ApiErrorCode::DomainNotAvailable, (string) $item->domain_name);
                }
            }
        }

        $deadline = min($deadline, microtime(true) + config()->integer('northname.checkout.transfer_check_seconds'));

        foreach ($byBackend as $backend => $kinds) {
            $results = $this->answers(RegistryBackend::from($backend), $kinds['transfer'] ?? [], $deadline);

            foreach ($kinds['transfer'] ?? [] as $item) {
                if (($results[(string) $item->domain_name] ?? null)?->available === true) {
                    $item->delete();

                    throw new CheckoutProblem(__('Nobody has :domain, so there is nothing to move. It was removed from your cart; you can register it instead.', ['domain' => LocaleFormat::domain((string) $item->domain_name)]), ApiErrorCode::DomainNotRegistered, (string) $item->domain_name);
                }
            }
        }
    }

    /**
     * An adapter may answer only part of a long list, to keep a search short. Here the customer waits for an order, so the
     * rest is asked for again until it is there, nothing more comes, or time is up.
     *
     * @param  list<CartItem>  $items
     * @return array<string, Availability>
     */
    private function answers(RegistryBackend $backend, array $items, float $deadline): array
    {
        $names = array_map(fn (CartItem $item): string => (string) $item->domain_name, $items);
        $results = [];

        while (($left = array_values(array_diff($names, array_keys($results)))) !== [] && microtime(true) < $deadline) {
            try {
                $answers = array_diff_key($this->backends->for($backend)->check($left), $results);
            } catch (Throwable $exception) {
                report($exception);

                break;
            }

            if ($answers === []) {
                break;
            }

            $results += $answers;
        }

        return $results;
    }
}
