<?php

namespace App\Notifications;

use App\Models\Order;
use App\Support\Localization\LocaleFormat;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * An order Northname decided not to go through with (P47). It says the money is on its way back and how to ask
 * about it; it does not say what tripped the check, because that would be a recipe for getting round it.
 */
class OrderRejected extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public Order $order, public int $refundedCents) {}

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
            ->subject(__('We could not complete order :number', ['number' => OrderPlaced::number($this->order)]))
            ->line(__('We are sorry: we could not complete your order :number, and nothing has been registered.', ['number' => OrderPlaced::number($this->order)]));

        if ($this->refundedCents > 0) {
            $message->line(__('We have refunded :amount in full.', ['amount' => LocaleFormat::money($this->refundedCents)]));
        }

        return $message
            ->line(__('If you think this is a mistake, please reply to this message and we will look at it again.'))
            ->action(__('Your account'), route('account'));
    }
}
