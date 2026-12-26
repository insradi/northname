<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * The yearly "confirm your details" email (P53): the holder details the registries have, the reminder ICANN's Whois
 * Data Reminder Policy asks for, and one link to confirm them or see how to correct them.
 */
class ConfirmYourDetails extends Notification implements ShouldQueue
{
    use Queueable;

    /**
     * @param  list<array{name: string, organization: ?string, email: string, phone: string, address: list<string>, country: string, domains: list<string>}>  $holders
     */
    public function __construct(
        public array $holders,
        public string $link,
        public bool $forOwners,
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
        $message = (new MailMessage)
            ->subject(__('Please check the holder details of your domains'))
            ->line(__('Once a year we ask you to check the details the registries have about the holder of your domains. This is what they have now:'));

        foreach ($this->holders as $holder) {
            $who = $holder['organization'] !== null && $holder['organization'] !== ''
                ? $holder['organization'].' ('.$holder['name'].')'
                : $holder['name'];

            // One paragraph per holder, the lines kept apart by Markdown's line breaks.
            $message->line(implode("  \n", [
                __('Holder: :name', ['name' => $who]),
                ...$holder['address'],
                $holder['country'],
                __('Email: :email', ['email' => $holder['email']]),
                __('Phone: :phone', ['phone' => $holder['phone']]),
                __('Domains: :domains', ['domains' => implode(', ', $holder['domains'])]),
            ]));
        }

        return $message
            ->line(__('Wrong or false details can be grounds for cancelling a domain registration, so please keep them right.'))
            ->action(__('Confirm or correct the details'), $this->link)
            ->line($this->forOwners
                ? __('If something has changed, correct it in your account under Holder details. A new holder, name or email address goes through us: reply to this email.')
                : __('If something has changed, reply to this email and we will correct it.'));
    }
}
