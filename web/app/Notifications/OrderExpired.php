<?php

namespace App\Notifications;

use App\Models\Order;
use App\Models\User;
use App\Support\Localization\LocaleFormat;
use App\Support\Localization\Locales;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * An unpaid order ran out of time. Nothing was registered; anything paid towards it went to account credit.
 */
class OrderExpired extends Notification implements ShouldQueue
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
        $locale = $notifiable instanceof User ? $notifiable->preferredLocale() : Locales::default();

        $message = (new MailMessage)
            ->subject(__('Your :brand order :number was cancelled', ['number' => OrderPlaced::number($this->order)]));

        if ($this->creditedCents > 0) {
            return $message
                ->line(__('We did not receive the full payment for your order in time, so it was cancelled and no domains were registered.'))
                ->line(__('The :amount you paid was added to your account credit, and you can use it for your next order.', ['amount' => LocaleFormat::money($this->creditedCents)]))
                ->action(__('Search for domains again'), route('home', ['locale' => $locale]));
        }

        return $message
            ->line(__('We did not receive payment for your order in time, so it was cancelled. No domains were registered and nothing was charged.'))
            ->action(__('Search for domains again'), route('home', ['locale' => $locale]));
    }
}
