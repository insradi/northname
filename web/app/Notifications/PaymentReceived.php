<?php

namespace App\Notifications;

use App\Models\Order;
use App\Orders\OrderKind;
use App\Support\Localization\LocaleFormat;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * The payment for an order arrived in full: registration has started (or the renewal, or the credit was added).
 */
class PaymentReceived extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public Order $order, public int $creditedCents = 0) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $message = (new MailMessage)
            ->subject(__('Payment received for order :number', ['number' => OrderPlaced::number($this->order)]))
            ->line(match (OrderKind::of($this->order)) {
                OrderKind::TopUp => __('Thank you, your payment arrived. :amount was added to your account credit.', ['amount' => LocaleFormat::money($this->order->total_cents)]),
                OrderKind::Restore => __('Thank you, your payment arrived. The restore has started, and we will email you when it is done.'),
                OrderKind::Renew => __('Thank you, your payment arrived. The renewal has started, and we will email you when it is done.'),
                OrderKind::Register => __('Thank you, your payment arrived. Registration has started, and we will email you when your domains are ready.'),
                default => __('Thank you, your payment arrived. We have started, and will email you when everything is done.'),
            });

        if ($this->creditedCents > 0) {
            $message->line(__('You paid :amount more than the order total. It was added to your account credit.', ['amount' => LocaleFormat::money($this->creditedCents)]));
        }

        return $message->action(__('View your order'), route('account.orders.show', $this->order->uuid));
    }
}
