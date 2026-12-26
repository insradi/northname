<?php

namespace App\Notifications;

use App\Helpdesk\SupportEmails;
use App\Support\Localization\LocaleFormat;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

/**
 * What somebody wrote to the owner of a domain that is for sale (P61), through the form behind its page. The answer goes
 * straight to whoever wrote. It is a stranger's text, so it is shown exactly as typed, with nothing in it to click.
 */
class MessageToOwner extends Notification implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public function __construct(
        public string $domain,
        public string $name,
        public string $email,
        public string $message,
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
        $domain = LocaleFormat::domain($this->domain);
        $mail = (new MailMessage)
            ->subject(__('A message about :domain', ['domain' => $domain]))
            ->line(__('Somebody wrote to you with the form on the page of :domain, which says the domain is for sale:', ['domain' => $domain]));

        $from = __('Name').': '.$this->name."\n".__('Email').': '.$this->email;

        foreach ([...SupportEmails::paragraphs($from), ...SupportEmails::paragraphs($this->message)] as $paragraph) {
            $mail->line($paragraph);
        }

        return $mail
            ->action(__('Change what the page says'), route('account.domains.web', ['domain' => $this->domain]))
            ->line(__('We don’t know who wrote this and haven’t checked it. If you reply to this email, your answer goes to them, and they see your address.'))
            ->withSymfonyMessage(function (Email $email): void {
                $email->replyTo(new Address($this->email, $this->name));
            });
    }
}
