<?php

namespace App\Notifications;

use App\Privacy\Period;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Sent when a customer closes their Northname account (P57): what happens to their details, and what the law has us
 * keep.
 */
class AccountClosed extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public int $days) {}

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
            ->subject(__('Your :brand account is closed'))
            ->line(__('You closed your :brand account. You can no longer sign in, and we remove your details within :period.', ['period' => Period::days($this->days)]))
            ->line(__('Invoices and payment records stay as long as the bookkeeping rules require, and the record of the emails we sent you for :period. Our privacy policy lists how long we keep each thing.', [
                'period' => Period::years(config()->integer('northname.retention.email_record_years')),
            ]))
            ->line(__('If you didn’t close your account yourself, reply to this email at once.'));
    }
}
