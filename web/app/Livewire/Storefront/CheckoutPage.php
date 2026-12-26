<?php

namespace App\Livewire\Storefront;

use App\Billing\Invoices\EInvoice;
use App\Billing\Vat\VatEngine;
use App\Checkout\Agreements;
use App\Checkout\Checkout;
use App\Checkout\CheckoutProblem;
use App\Checkout\PaymentMethods;
use App\ClientArea\CurrentAccount;
use App\Enums\ContactType;
use App\Enums\PaymentGateway;
use App\Enums\PaymentRequestStatus;
use App\Enums\RegistryBackend;
use App\Livewire\Concerns\ChoosesHolder;
use App\Livewire\Concerns\TakesPromoCodes;
use App\Models\Account;
use App\Models\CartItem;
use App\Models\User;
use App\Payments\Gateways;
use App\Pricing\Quote;
use App\Privacy\Period;
use App\Storefront\CartManager;
use App\Storefront\CartRows;
use App\Support\Localization\LocaleFormat;
use App\Support\Localization\Locales;
use App\Whois\WhoisPrivacy;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Locked;
use Livewire\Component;

/**
 * Checkout (P30): who the domains are registered to, the terms per registry, and how to pay. Placing the order is
 * App\Checkout\Checkout; this page only collects the answers.
 */
class CheckoutPage extends Component
{
    use ChoosesHolder, TakesPromoCodes;

    public const FIELDS = [
        'type', 'first_name', 'last_name', 'organization', 'registration_number', 'email', 'phone', 'address_line1',
        'address_line2', 'city', 'postal_code', 'state', 'country_code', 'fi_identity', 'fi_birth_date', 'fi_holder_type',
    ];

    #[Locked]
    public string $locale = 'en';

    /**
     * Billing details kept on the account (P35): the VAT ID and, while e-invoicing is switched on, where the
     * customer's e-invoices go.
     *
     * @var array<string, string|null>
     */
    public array $billing = [];

    /** @var array<string, bool> */
    public array $accepted = [];

    /**
     * WHOIS privacy (P67): whether the public record hides the holder. It follows the kind of holder until the customer
     * decides.
     */
    public bool $hidden = true;

    #[Locked]
    public bool $hiddenDecided = false;

    /** Empty until the customer chooses: no method may be chosen in advance (PaymentMethods). */
    public string $gateway = '';

    public ?string $problem = null;

    /** The total on the page. If it is another one by the time the customer orders, they look again first. */
    #[Locked]
    public int $shownCents = 0;

    public function mount(?string $locale = null): void
    {
        $this->locale = Locales::supportedOrNull($locale) ?? app()->getLocale();
        Locales::apply($this->locale);

        $account = $this->account();
        $this->startWithHolder($account->contacts()->own()->orderByDesc('is_default')->orderBy('id')->first());

        $this->billing = [
            'vat_id' => $account->getAttribute('vat_id'),
            'einvoice_address' => $account->getAttribute('einvoice_address'),
            'einvoice_operator' => $account->getAttribute('einvoice_operator'),
        ];
    }

    public function hydrate(): void
    {
        Locales::apply($this->locale);
    }

    public function updatedHidden(): void
    {
        $this->hiddenDecided = true;
    }

    public function place(): mixed
    {
        $this->problem = null;
        $this->resetErrorBag();

        $account = $this->account();
        $user = Auth::user();
        $cart = app(CartManager::class)->current();
        $checkout = app(Checkout::class);
        $lines = $checkout->lines($cart, $account);
        $backends = $checkout->backends($lines);

        if (! $user instanceof User || $cart === null || $backends === []) {
            $this->problem = __('Your cart is empty.');

            return null;
        }

        // Ordering spends the account's money (P40): a technical member switches to their own account to buy.
        if ($user->roleIn($account)?->managesMoney() !== true) {
            $this->problem = __('Only the account’s owners and billing members can do this.');

            return null;
        }

        $contact = $this->saveHolder($backends);

        if ($contact === null) {
            $this->problem = __('Please check the holder’s details.');

            return null;
        }

        // The VAT ID decides the VAT on this order, so it is saved before the order is placed (P35).
        $this->saveBillingDetails($account);

        $gateway = PaymentGateway::tryFrom($this->gateway);
        $free = $checkout->total($lines) === 0;
        $asked = $this->privacyOf($lines)['choice'] !== [];

        if ($gateway === null && ! $free) {
            $this->problem = __('Choose a payment method.');

            return null;
        }

        try {
            $order = $checkout->place($account, $user, $cart, $contact, array_keys(array_filter($this->accepted)), $gateway, request()->ip(), $asked ? $this->hidden : null, $this->shownCents);
        } catch (CheckoutProblem $problem) {
            $this->problem = $problem->getMessage();
            $this->dispatch('cart-updated');

            return null;
        }

        // Gateways with their own payment page (PayPal) go straight there; the order page has the link too.
        $request = $order->paymentRequests()->latest('id')->first();
        $gateways = app(Gateways::class);

        if ($request !== null && $request->status === PaymentRequestStatus::Open && $gateways->has($request->gateway)) {
            $redirectUrl = $gateways->for($request->gateway)->instructions($request)->redirectUrl;

            if ($redirectUrl !== null) {
                return $this->redirect($redirectUrl);
            }
        }

        return $this->redirectRoute('account.orders.show', ['order' => $order->uuid]);
    }

    public function render(CartRows $cartRows): View
    {
        $checkout = app(Checkout::class);
        $cart = app(CartManager::class)->current();
        $account = $this->account();
        $lines = $checkout->lines($cart, $account);
        $backends = $checkout->backends($lines);
        $rows = $cartRows->rows($lines);
        $total = $checkout->total($lines);
        $orderable = $rows !== [] && array_all($rows, fn (array $row): bool => $row['price_cents'] !== null);
        $this->shownCents = $total;

        if (! $this->hiddenDecided) {
            $this->hidden = WhoisPrivacy::byDefault(ContactType::tryFrom((string) ($this->contact['type'] ?? '')) ?? ContactType::Person);
        }

        return view('livewire.storefront.checkout-page', [
            // A price that has changed is said when the customer orders, not here.
            'rows' => array_map(fn (array $row): array => ['changed_from' => null] + $row, $rows),
            'codes' => $cartRows->codes($cart, $lines, $account),
            'total' => $total,
            'orderable' => $orderable,
            'free' => $orderable && $total === 0,
            'transfers' => array_any($rows, fn (array $row): bool => $row['transfer']),
            'registers' => array_any($rows, fn (array $row): bool => ! $row['transfer']),
            'agreements' => app(Agreements::class)->for($backends),
            'methods' => $this->methods($total),
            'eInvoicing' => app(EInvoice::class)->enabled(),
            'renewalLead' => self::renewalLead($backends),
            'privacy' => $this->privacyOf($lines),
            ...$this->holderForm($backends, $this->locale),
        ]);
    }

    /**
     * The domains whose public record the customer decides about (P67), and those whose ending doesn't allow it.
     *
     * @param  list<array{item: CartItem, quote: Quote|null}>  $lines
     * @return array{choice: list<string>, never: list<string>}
     */
    private function privacyOf(array $lines): array
    {
        $names = ['choice' => [], 'never' => []];

        foreach ($lines as $line) {
            $tld = $line['item']->tld;

            if (WhoisPrivacy::offered($tld)) {
                $names['choice'][] = LocaleFormat::domain((string) $line['item']->domain_name);
            } elseif ($tld?->supports_privacy === false) {
                $names['never'][] = LocaleFormat::domain((string) $line['item']->domain_name);
            }
        }

        return $names;
    }

    /**
     * How long before they expire the domains in the cart would renew by themselves. The customer must see it right
     * before ordering, so .ax, which is renewed by hand and earlier, is named when it is in the cart.
     *
     * @param  list<RegistryBackend>  $backends
     */
    private static function renewalLead(array $backends): string
    {
        $days = config()->integer('northname.renewals.default_lead_days');
        $period = Period::days($days);

        return in_array(RegistryBackend::AxManual, $backends, true)
            ? __(':period (:longer for .ax)', ['period' => $period, 'longer' => Period::days(config()->integer('northname.renewals.lead_days.ax_manual', $days))])
            : $period;
    }

    /**
     * Keeps the VAT ID and the e-invoice address on the account. An unreadable VAT ID is simply not stored: it only
     * ever moves VAT in the customer's favour, and VIES has the last word anyway.
     */
    private function saveBillingDetails(Account $account): void
    {
        $text = fn (string $field): ?string => is_string($this->billing[$field] ?? null) && trim($this->billing[$field]) !== ''
            ? mb_substr(trim($this->billing[$field]), 0, 40)
            : null;
        $attributes = ['vat_id' => app(VatEngine::class)->normalizeVatId($text('vat_id'))];

        if (app(EInvoice::class)->enabled()) {
            $attributes['einvoice_address'] = $text('einvoice_address');
            $attributes['einvoice_operator'] = $text('einvoice_operator');
        }

        $account->update($attributes);
    }

    /**
     * @return array<string, string>
     */
    private function methods(int $total): array
    {
        $account = $this->account();
        $methods = app(PaymentMethods::class)->available($account, $total);

        if (isset($methods[PaymentGateway::AccountCredit->value])) {
            $methods[PaymentGateway::AccountCredit->value] = __('Account credit (balance :balance)', ['balance' => LocaleFormat::money($account->creditBalanceCents())]);
        }

        return $methods;
    }

    protected function holderAccount(): ?Account
    {
        return $this->account();
    }

    private function account(): Account
    {
        $user = Auth::user();
        $account = $user instanceof User ? app(CurrentAccount::class)->for($user) : null;

        abort_unless($account instanceof Account, 403);

        return $account;
    }
}
