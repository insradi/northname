<?php

namespace App\Notifications;

use App\Checkout\PaymentMethods;
use App\Enums\RefundStatus;
use App\Models\Refund;
use App\Support\Localization\LocaleFormat;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Money went back to the customer's own payment method (P32 PayPal, P33 BTCPay pull payments; others from P36).
 */
class PaymentRefunded extends Notification implements ShouldQueue
{
    use Queueable;

    /**
     * @param  string|null  $claimUrl  Where the customer collects the refund (BTCPay: a pull payment for their own address)
     */
    public function __construct(public Refund $refund, public ?string $claimUrl = null) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $payment = $this->refund->payment;
        $method = $payment === null ? __('your payment method') : PaymentMethods::label($payment->gateway);
        $amount = LocaleFormat::money($this->refund->amount_cents);

        $message = (new MailMessage)->subject(__('We refunded :amount', ['amount' => $amount]));

        if ($this->claimUrl !== null) {
            return $message
                ->line(__('We are refunding :amount to you in bitcoin.', ['amount' => $amount]))
                ->line(__('Open the link, enter the address of your own bitcoin wallet and claim the refund. It is sent once we approve the claim.'))
                ->action(__('Claim your refund'), $this->claimUrl);
        }

        return $message
            ->line(__('We refunded :amount to you with :method.', ['amount' => $amount, 'method' => $method]))
            ->line($this->refund->status === RefundStatus::Pending
                ? __('The refund is still being processed and should reach you within a few days.')
                : __('It should show in your account within a few days, depending on your bank or card.'))
            ->action(__('Your account'), route('account'));
    }
}
