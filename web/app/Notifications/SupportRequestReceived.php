<?php

namespace App\Notifications;

use App\Helpdesk\ReplyAddress;
use App\Helpdesk\SupportEmails;
use App\Helpdesk\SupportLinks;
use App\Models\SupportTicket;
use App\Privacy\Period;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * The acknowledgement of a support request (P58): its number, when to expect an answer, and the way back to the
 * conversation. It never repeats what was written: through the public form anyone can give any address.
 */
class SupportRequestReceived extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public SupportTicket $ticket) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $ticket = $this->ticket;

        $message = SupportEmails::message($ticket, automatic: true)
            ->line(__('Thank you for writing to us. We usually answer within :period, and we will email you when we do.', [
                'period' => Period::minutes(config()->integer('northname.support.response_hours') * 60),
            ]))
            ->line(__('Your request number is :reference.', ['reference' => $ticket->reference()]))
            ->action(__('Open the conversation'), SupportLinks::conversation($ticket));

        if ($ticket->isGuest()) {
            $message->line(__('The link works for :period. After that, write to us again and mention your request number.', [
                'period' => Period::days(config()->integer('northname.support.guest_link_days')),
            ]));
        }

        return $message->line(ReplyAddress::threadsByEmail()
            ? __('To add something, reply to this email or write in the conversation.')
            : __('To add something, write in the conversation.'));
    }
}
