<?php

namespace App\Notifications;

use App\Models\Payment;
use App\Support\Localization\LocaleFormat;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * A payment arrived for an order that was no longer waiting for it (cancelled, or paid already), so it went to
 * account credit instead.
 */
class PaymentCredited extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public Payment $payment, public int $creditedCents) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject(__('Your payment was added to your account credit'))
            ->line(__('We received :amount for an order that was no longer waiting for payment, so nothing was registered with it.', [
                'amount' => LocaleFormat::money($this->creditedCents),
            ]))
            ->line(__('The money is not lost: it was added to your account credit, and you can use it for your next order.'))
            ->action(__('See your account credit'), route('account'));
    }
}
