<?php

namespace App\Notifications;

use App\Checkout\PaymentMethods;
use App\Enums\PaymentGateway;
use App\Models\User;
use App\Renewals\NoticeKind;
use App\Support\Localization\LocaleFormat;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\HtmlString;
use Throwable;

/**
 * An email about a domain's expiry (P42), in the reader's language: reminders before it expires, automatic renewal
 * (done, or short of credit), and what happens after expiry. Every price is today's price, never a promise.
 *
 * The facts are worked out when the notice is sent (App\Renewals\RenewalNotices), so a queued email says what was true
 * then. Owners and billing members get the links to pay; the domain's holder, when they aren't one of them, gets the
 * same news without links, because the law has registrars tell the holder (Act 917/2014 § 170).
 */
class DomainExpiryNotice extends Notification implements ShouldQueue
{
    use Queueable;

    /**
     * @param  string  $kind  A NoticeKind value
     * @param  array<string, mixed>  $facts
     */
    public function __construct(public string $kind, public array $facts) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $domain = LocaleFormat::domain($this->text('domain'));
        $payer = $notifiable instanceof User;
        $message = new MailMessage;

        if (NoticeKind::daysOf($this->kind) !== null) {
            $this->beforeExpiry($message, $domain, $payer);
        } elseif ($this->kind === NoticeKind::CREDIT_SHORT) {
            $this->creditShort($message, $domain);
        } elseif ($this->kind === NoticeKind::AUTO_RENEWED) {
            $this->autoRenewed($message, $domain);
        } elseif ($this->kind === NoticeKind::EXPIRED) {
            $this->expired($message, $domain, $payer);
        } elseif ($this->kind === NoticeKind::REDEMPTION) {
            $this->redemption($message, $domain, $payer);
        } elseif ($this->kind === NoticeKind::LAST_CHANCE) {
            $this->lastChance($message, $domain, $payer);
        } else {
            $message->subject(__(':domain has been deleted', ['domain' => $domain]))
                ->line(__(':domain was not renewed, and the registry has deleted it.', ['domain' => $domain]))
                ->line(__('The name is now free for anyone to register, you included.'));

            if ($payer) {
                $message->action(__('Your domains'), route('account.domains'));
            }
        }

        if (! $payer) {
            $message->line(__('You get this email because you are the holder of :domain. If someone else looks after the domain for you, make sure they know.', ['domain' => $domain]));
        }

        return $message;
    }

    private function beforeExpiry(MailMessage $message, string $domain, bool $payer): void
    {
        $message->subject(__(':domain expires on :date', ['domain' => $domain, 'date' => $this->date('expires_at')]))
            ->line(__(':domain expires on :date.', ['domain' => $domain, 'date' => $this->date('expires_at')]));

        if ($this->waitingOrder($message, $payer)) {
            return;
        }

        $message->line($this->renewalPlan())
            // What not renewing means, which Traficom has registrars explain (P53).
            ->line(__('If it isn’t renewed, it stops working when it expires: websites and email that use it go offline. Later the registry deletes it, and anyone can register it.'));

        if ($payer) {
            $message->action(__('Renew :domain', ['domain' => $domain]), $this->domainUrl());
        }
    }

    /**
     * What will happen at expiry: automatic renewal from credit, a shortfall, or nothing unless someone renews.
     */
    private function renewalPlan(): string
    {
        $price = $this->cents('renew_cents');
        $credit = $this->cents('credit_cents') ?? 0;

        if (! $this->flag('auto_renew')) {
            return $price === null
                ? __('Automatic renewal is off, so it expires unless it is renewed. Contact us to renew it.')
                : __('Automatic renewal is off, so it expires unless it is renewed. A year costs :price at today’s price.', ['price' => LocaleFormat::money($price)]);
        }

        if ($price === null) {
            return __('Automatic renewal is on, but this ending can’t be renewed online right now. Contact us and we will sort it out.');
        }

        if ($this->flag('auto_renew_tried')) {
            return __('Automatic renewal did not go through this time. Renew it yourself, or contact us.');
        }

        // The day automatic renewal is tried first, while it is still ahead.
        $from = $this->carbon('auto_renew_from');
        $on = $from !== null && $from->isFuture() ? LocaleFormat::date($from) : null;

        if ($credit >= $price) {
            return $on !== null
                ? __('Automatic renewal is on: on :date we renew it for a year from your account credit, at today’s price of :price.', ['date' => $on, 'price' => LocaleFormat::money($price)])
                : __('Automatic renewal is on: we renew it for a year from your account credit, at today’s price of :price.', ['price' => LocaleFormat::money($price)]);
        }

        return $on !== null
            ? __('Automatic renewal is on, but your account credit (:credit) doesn’t cover the renewal, :price a year at today’s price. Add credit before :date, or renew it now with another payment method.', ['credit' => LocaleFormat::money($credit), 'price' => LocaleFormat::money($price), 'date' => $on])
            : __('Automatic renewal is on, but your account credit (:credit) doesn’t cover the renewal, :price a year at today’s price. Add credit, or renew it now with another payment method.', ['credit' => LocaleFormat::money($credit), 'price' => LocaleFormat::money($price)]);
    }

    /**
     * Automatic renewal is due and the credit is short: a link for every way to pay, and for adding credit.
     */
    private function creditShort(MailMessage $message, string $domain): void
    {
        $price = LocaleFormat::money($this->cents('renew_cents') ?? 0);

        $message->subject(__('We couldn’t renew :domain automatically', ['domain' => $domain]))
            ->line(__('Automatic renewal of :domain is due, but your account credit (:credit) doesn’t cover the :price a year costs at today’s price.', [
                'domain' => $domain,
                'credit' => LocaleFormat::money($this->cents('credit_cents') ?? 0),
                'price' => $price,
            ]))
            ->line(__(':domain expires on :date. Renew it with any of these, or add credit and we renew it automatically:', ['domain' => $domain, 'date' => $this->date('expires_at')]));

        foreach ($this->methods() as $gateway) {
            $message->line($this->link(__('Renew with :method', ['method' => PaymentMethods::label($gateway)]), $this->domainUrl($gateway)));
        }

        $message->line($this->link(__('Add account credit'), route('account.credit')))
            ->action(__('Renew :domain', ['domain' => $domain]), $this->domainUrl());
    }

    /**
     * A link in the text itself, in the Markdown that emails are made from.
     */
    private function link(string $text, string $url): HtmlString
    {
        return new HtmlString('['.e($text).']('.$url.')');
    }

    private function autoRenewed(MailMessage $message, string $domain): void
    {
        $message->subject(__(':domain is being renewed automatically', ['domain' => $domain]))
            ->line(__('Automatic renewal is on, so we are renewing :domain for a year. :price was paid from your account credit.', [
                'domain' => $domain,
                'price' => LocaleFormat::money($this->cents('charged_cents') ?? 0),
            ]))
            ->line(__('Your account credit is now :credit.', ['credit' => LocaleFormat::money($this->cents('credit_after_cents') ?? 0)]));

        $until = $this->carbon('expires_at')?->addYearNoOverflow();

        if ($until !== null) {
            $message->line(__('Once the registry has renewed it, :domain is paid until :date.', ['domain' => $domain, 'date' => LocaleFormat::date($until)]));
        }

        $order = $this->text('order');

        if ($order !== '') {
            $message->action(__('View your order'), route('account.orders.show', $order));
        }
    }

    private function expired(MailMessage $message, string $domain, bool $payer): void
    {
        $message->subject(__(':domain has expired', ['domain' => $domain]))
            ->line(__(':domain expired on :date. Websites and email that use it may stop working.', ['domain' => $domain, 'date' => $this->date('expires_at')]));

        if ($this->waitingOrder($message, $payer)) {
            return;
        }

        $price = $this->cents('renew_cents');
        $until = $this->carbon('renew_by');

        if ($until === null) {
            $message->line(__('Renew it as soon as you can: the registry keeps an expired domain only for a short time.'));
        } elseif ($price === null) {
            $message->line(__('You can still renew it until :date. Contact us and we will sort it out.', ['date' => LocaleFormat::date($until)]));
        } else {
            $message->line(__('You can still renew it until :date at the usual price: :price for a year at today’s price.', ['date' => LocaleFormat::date($until), 'price' => LocaleFormat::money($price)]));
        }

        if ($payer) {
            $message->action(__('Renew :domain', ['domain' => $domain]), $this->domainUrl());
        }
    }

    private function redemption(MailMessage $message, string $domain, bool $payer): void
    {
        $message->subject(__(':domain can now only be restored', ['domain' => $domain]))
            ->line(__('The grace period of :domain is over, and the registry holds it in redemption.', ['domain' => $domain]));

        if ($this->waitingOrder($message, $payer)) {
            return;
        }

        $message->line($this->restoreLine());

        if ($payer) {
            $message->action(__('Restore :domain', ['domain' => $domain]), $this->domainUrl());
        }
    }

    private function lastChance(MailMessage $message, string $domain, bool $payer): void
    {
        $restoring = $this->text('stage') === 'redemption';

        $message->subject(__('Last chance to keep :domain', ['domain' => $domain]))
            ->line(__('After :date, :domain is deleted and anyone can register it.', ['domain' => $domain, 'date' => $this->date('kept_until')]));

        if ($this->waitingOrder($message, $payer)) {
            return;
        }

        $price = $this->cents($restoring ? 'restore_cents' : 'renew_cents');

        if ($price === null) {
            $message->line($restoring ? __('Contact us to restore it.') : __('Contact us to renew it.'));
        } else {
            $message->line($restoring
                ? __('Restoring it costs :price at today’s price: the registry’s restore fee and a year’s renewal.', ['price' => LocaleFormat::money($price)])
                : __('Renewing it for a year costs :price at today’s price.', ['price' => LocaleFormat::money($price)]));
        }

        if ($payer) {
            $message->action($restoring ? __('Restore :domain', ['domain' => $domain]) : __('Renew :domain', ['domain' => $domain]), $this->domainUrl());
        }
    }

    private function restoreLine(): string
    {
        $price = $this->cents('restore_cents');
        $until = $this->carbon('restore_by');

        if ($until === null) {
            return __('It can still be restored for a while. Contact us and we will sort it out.');
        }

        return $price === null
            ? __('You can still restore it until :date. Contact us and we will sort it out.', ['date' => LocaleFormat::date($until)])
            : __('You can still restore it until :date. Restoring costs :price at today’s price: the registry’s restore fee and a year’s renewal.', ['date' => LocaleFormat::date($until), 'price' => LocaleFormat::money($price)]);
    }

    /**
     * A renewal or restore order already waits for payment: the one thing to do is pay it.
     */
    private function waitingOrder(MailMessage $message, bool $payer): bool
    {
        $order = $this->text('waiting_order');

        if ($order === '') {
            return false;
        }

        $message->line(__('A renewal is waiting for payment. Pay it to keep the domain.'));

        if ($payer) {
            $message->action(__('Pay the renewal'), route('account.orders.show', $order));
        }

        return true;
    }

    /**
     * The ways to pay that can be linked to straight away: every method except credit, which "add credit" covers.
     *
     * @return list<PaymentGateway>
     */
    private function methods(): array
    {
        $methods = [];

        foreach (is_array($this->facts['methods'] ?? null) ? $this->facts['methods'] : [] as $value) {
            $gateway = is_string($value) ? PaymentGateway::tryFrom($value) : null;

            if ($gateway !== null && $gateway !== PaymentGateway::AccountCredit) {
                $methods[] = $gateway;
            }
        }

        return $methods;
    }

    /**
     * The domain page's renewal form, with a payment method chosen in advance.
     */
    private function domainUrl(?PaymentGateway $gateway = null): string
    {
        $parameters = ['domain' => $this->text('domain')];

        if ($gateway !== null) {
            $parameters['pay'] = $gateway->value;
        }

        return route('account.domains.show', $parameters).'#renew';
    }

    private function text(string $key): string
    {
        $value = $this->facts[$key] ?? '';

        return is_scalar($value) ? (string) $value : '';
    }

    private function cents(string $key): ?int
    {
        $value = $this->facts[$key] ?? null;

        return is_int($value) ? $value : null;
    }

    private function flag(string $key): bool
    {
        return ($this->facts[$key] ?? false) === true;
    }

    private function carbon(string $key): ?CarbonImmutable
    {
        $value = $this->text($key);

        if ($value === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse($value);
        } catch (Throwable) {
            return null;
        }
    }

    private function date(string $key): string
    {
        $date = $this->carbon($key);

        return $date === null ? '–' : LocaleFormat::date($date);
    }
}
