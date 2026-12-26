<?php

namespace App\Notifications;

use App\Helpdesk\ReplyAddress;
use App\Helpdesk\SupportEmails;
use App\Helpdesk\SupportLinks;
use App\Models\SupportMessage;
use App\Models\SupportTicket;
use App\Privacy\Period;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Our answer to a support request (P58), with the way back to the conversation. The customer answers there, or, once
 * the support address receives email (P62), by replying.
 */
class SupportRequestAnswered extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public SupportTicket $ticket,
        public SupportMessage $answer,
    ) {}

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

        $message = SupportEmails::message($ticket, automatic: false)
            ->line(__('We answered your support request :reference:', ['reference' => $ticket->reference()]));

        foreach (SupportEmails::paragraphs($this->answer->body) as $paragraph) {
            $message->line($paragraph);
        }

        $message->action(__('Open the conversation'), SupportLinks::conversation($ticket));

        if ($ticket->isGuest()) {
            $message->line(__('The link works for :period. After that, write to us again and mention your request number.', [
                'period' => Period::days(config()->integer('northname.support.guest_link_days')),
            ]));
        }

        return $message->line(ReplyAddress::threadsByEmail()
            ? __('To answer, reply to this email or write in the conversation.')
            : __('To answer, write in the conversation.'));
    }
}
