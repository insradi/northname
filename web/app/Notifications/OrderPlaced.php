<?php

namespace App\Notifications;

use App\Checkout\Agreements;
use App\Checkout\PaymentMethods;
use App\Enums\OrderStatus;
use App\Enums\PaymentGateway;
use App\Legal\LegalPdf;
use App\Models\Order;
use App\Models\OrderItemDiscount;
use App\Orders\OrderKind;
use App\Payments\Gateways;
use App\Promotions\Discounts;
use App\Support\Localization\LocaleFormat;
use Carbon\CarbonInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Confirmation of a placed order or credit top-up, in the customer's language: what was ordered, the total, and how
 * and when to pay (the bank details and reference for a bank transfer). An order paid from credit says so instead. The
 * terms and the instructions on withdrawal are attached (P50): a customer must get them in a form they can keep before
 * the work starts (Consumer Protection Act 6:13 §).
 */
class OrderPlaced extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public Order $order) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $order = $this->order->refresh();
        $pdf = app(LegalPdf::class);
        $message = $this->confirmation($order);

        if ($order->agreements()->where('key', Agreements::START_NOW)->exists()) {
            $message->line(__('You asked us to start at once, so for each domain your right of withdrawal ends when the registry has carried out the order.'));
        }

        return $message
            ->line(__('Our terms, the instructions on withdrawal and the withdrawal form are attached.'))
            ->attachData($pdf->render(), $pdf->fileName(), ['mime' => 'application/pdf']);
    }

    private function confirmation(Order $order): MailMessage
    {
        $kind = OrderKind::of($order);
        $topUp = $kind === OrderKind::TopUp;
        $request = $order->paymentRequests()->latest('id')->first();
        $gateway = $request?->getAttribute('gateway');
        $expires = $order->getAttribute('expires_at');

        $message = (new MailMessage)->subject(__('Your :brand order :number', ['number' => self::number($order)]));

        if ($topUp) {
            $message->line(__('Thank you. We have your request to add :amount to your account credit.', ['amount' => LocaleFormat::money($order->total_cents)]));
        } else {
            $domains = $order->items()->pluck('domain_name')->map(fn (mixed $name): string => LocaleFormat::domain((string) $name))->implode(', ');
            $message->line(match ($kind) {
                OrderKind::Restore => __('Thank you. We have your order to restore :domains.', ['domains' => $domains]),
                OrderKind::Renew => __('Thank you. We have your order to renew :domains.', ['domains' => $domains]),
                OrderKind::Transfer => __('Thank you. We have your order to move :domains to :brand.', ['domains' => $domains]),
                default => __('Thank you. We have your order for :domains.', ['domains' => $domains]),
            })
                ->line(__('Total: :total', ['total' => LocaleFormat::money($order->total_cents)]));

            if ($order->discount_cents > 0) {
                $codes = OrderItemDiscount::query()->whereIn('order_item_id', $order->items()->select('id'))->distinct()->orderBy('code')->pluck('code')->implode(', ');
                $message->line(__(':amount has been taken off already (:codes).', ['amount' => LocaleFormat::money($order->discount_cents), 'codes' => $codes]));
            }

            // What each name costs to keep, so the first-year price is never the whole story (P72).
            foreach ($order->items()->with('tld')->get() as $item) {
                $renewal = app(Discounts::class)->renewalOf($item);

                if ($renewal !== null) {
                    $message->line(__(':domain renews at :price/yr at today’s price.', [
                        'domain' => LocaleFormat::domain((string) $item->domain_name),
                        'price' => LocaleFormat::money($renewal),
                    ]));
                }
            }

            $this->saysWhoIsPublic($order, $message);
        }

        if ($order->status !== OrderStatus::PendingPayment) {
            return $message
                ->line(match (true) {
                    $order->total_cents === 0 => __('There is nothing to pay. We have started, and will email you when everything is done.'),
                    $kind === OrderKind::Restore => __('Paid from your account credit. The restore has started, and we will email you when it is done.'),
                    $kind === OrderKind::Renew => __('Paid from your account credit. The renewal has started, and we will email you when it is done.'),
                    $kind === OrderKind::Register => __('Paid from your account credit. Registration has started, and we will email you when your domains are ready.'),
                    default => __('Paid from your account credit. We have started, and will email you when everything is done.'),
                })
                ->action(__('View your order'), route('account.orders.show', $order->uuid));
        }

        if ($gateway instanceof PaymentGateway && $expires instanceof CarbonInterface) {
            $message->line(__('Please pay with :method by :date.', [
                'method' => PaymentMethods::label($gateway),
                'date' => LocaleFormat::dateTime($expires),
            ]).' '.match ($kind) {
                OrderKind::TopUp => __('The credit is added as soon as the payment arrives.'),
                OrderKind::Restore => __('The restore starts as soon as the payment arrives.'),
                OrderKind::Renew => __('The renewal starts as soon as the payment arrives.'),
                OrderKind::Register => __('Registration starts as soon as the payment arrives.'),
                default => __('We start as soon as the payment arrives.'),
            });
        }

        $gateways = app(Gateways::class);

        if ($request !== null && $gateway instanceof PaymentGateway && $gateways->has($gateway)) {
            $instructions = $gateways->for($gateway)->instructions($request);
            $message->line($instructions->summary);

            foreach ($instructions->details as $label => $value) {
                $message->line("{$label}: {$value}");
            }
        }

        $message->action(__('View your order'), route('account.orders.show', $order->uuid));

        return match ($kind) {
            OrderKind::TopUp => $message,
            OrderKind::Restore => $message->line(__('If the order is not paid in time, it is cancelled, and the domain stays in redemption until the registry deletes it.')),
            OrderKind::Renew => $message->line($order->items()->count() === 1
                ? __('If the order is not paid in time, it is cancelled, and the domain keeps its current expiry date.')
                : __('If the order is not paid in time, it is cancelled, and the domains keep their current expiry dates.')),
            OrderKind::Transfer => $message->line(__('If the order is not paid in time, it is cancelled, and the domains stay where they are.')),
            default => $message->line(__('If the order is not paid in time, it is cancelled and the domains are not kept for you.')),
        };
    }

    /**
     * Whoever is about to be public (P67) reads it here, while there is still time to hide them.
     */
    private function saysWhoIsPublic(Order $order, MailMessage $message): void
    {
        if ($order->whois_privacy !== false) {
            return;
        }

        $domains = $order->items()->whereHas('tld', fn ($tld) => $tld->where('supports_privacy', true))->pluck('domain_name')
            ->map(fn (mixed $name): string => LocaleFormat::domain((string) $name))->implode(', ');

        if ($domains !== '') {
            $message->line(__('The public record (WHOIS) will show the holder’s name, address, email address and phone number to everyone for :domains. You can hide them on the domain’s page.', ['domains' => $domains]));
        }
    }

    /**
     * The number the customer sees.
     */
    public static function number(Order $order): string
    {
        return Order::numberFrom((string) $order->uuid);
    }
}
