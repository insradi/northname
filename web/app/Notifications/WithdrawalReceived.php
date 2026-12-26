<?php

namespace App\Notifications;

use App\Checkout\Withdrawals;
use App\Helpdesk\SupportEmails;
use App\Helpdesk\SupportLinks;
use App\Models\SupportTicket;
use App\Privacy\Period;
use App\Support\Localization\LocaleFormat;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * The confirmation of a notice of withdrawal (P50). The law wants it sent at once, in a form the customer can keep, with
 * what the notice said and the date and time it was sent (Consumer Protection Act 6:14 a §).
 */
class WithdrawalReceived extends Notification implements ShouldQueue
{
    use Queueable;

    /**
     * @param  bool  $cancelled  The order hadn't been paid, so it is cancelled already
     */
    public function __construct(public SupportTicket $ticket, public string $notice, public bool $cancelled) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $sent = ($this->ticket->created_at ?? now())->copy()->setTimezone(Withdrawals::TIMEZONE);

        $message = (new MailMessage)
            ->subject(__('We received your withdrawal (:reference)', ['reference' => $this->ticket->reference()]))
            ->line(__('You sent us this notice on :time, Finnish time:', ['time' => LocaleFormat::dateTime($sent)]));

        foreach (SupportEmails::paragraphs($this->notice) as $paragraph) {
            $message->line($paragraph);
        }

        $message->line($this->cancelled
            ? __('The order hadn’t been paid. We have cancelled it, and you owe nothing.')
            : __('We cancel what hasn’t been carried out yet and pay back what you paid for it within 14 days, the same way you paid. A domain that has already been registered, renewed or restored can’t be withdrawn from any more.'));

        if (! $this->cancelled) {
            $message->line(__('A person looks at your notice and usually answers within :period.', [
                'period' => Period::minutes(config()->integer('northname.support.response_hours') * 60),
            ]));
        }

        return $message
            ->action(__('Open the conversation'), SupportLinks::conversation($this->ticket))
            ->line(__('Keep this email: it shows when you withdrew.'));
    }
}
