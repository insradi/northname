<?php

namespace App\Notifications;

use App\Enums\OrderItemType;
use App\Models\OrderItem;
use App\Support\Localization\LocaleFormat;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * A paid domain could not be registered, renewed or transferred, and its price went back to account credit.
 */
class OrderItemRefunded extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public OrderItem $item, public int $amountCents) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $domain = LocaleFormat::domain((string) $this->item->domain_name);
        $amount = LocaleFormat::money($this->amountCents);

        return (new MailMessage)
            ->subject(__(':amount was added to your account credit', ['amount' => $amount]))
            ->line(match ($this->item->type) {
                OrderItemType::Renew => __('We could not renew :domain.', ['domain' => $domain]),
                OrderItemType::Restore => __('We could not restore :domain.', ['domain' => $domain]),
                OrderItemType::Transfer => __('We could not transfer :domain to :brand.', ['domain' => $domain]),
                default => __('We could not register :domain.', ['domain' => $domain]),
            })
            ->line(__('What you paid for it, :amount, was added to your account credit. You can use it for another domain.', ['amount' => $amount]))
            ->action(__('See your account credit'), route('account'));
    }
}
