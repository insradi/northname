<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * To the holder of domains that have moved to another account here (P66), when they are in neither account: the domains are
 * theirs, somebody else looks after them now and sees their details, and nobody else may have told them.
 */
class HolderOfMovedDomains extends Notification implements ShouldQueue
{
    use Queueable;

    /**
     * @param  non-empty-list<string>  $domains  Names as people read them
     * @param  bool  $newHolder  The receiver has asked for another holder
     */
    public function __construct(public array $domains, public bool $newHolder) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $count = count($this->domains);
        $list = implode(', ', array_slice($this->domains, 0, 50)).($count > 50 ? ' …' : '');

        return (new MailMessage)
            ->subject(trans_choice('Your domain :domain is in another account now|:count of your domains are in another account now', $count, ['domain' => $this->domains[0], 'count' => $count]))
            ->line(__('You are the holder of :domains.', ['domains' => $list]))
            ->line(trans_choice('The customer of :brand who looked after it has given it to another one, who sees your contact details from now on.|The customer of :brand who looked after them has given them to another one, who sees your contact details from now on.', $count))
            ->line($this->newHolder
                ? __('That customer has also asked to make somebody else the holder. For a .fi domain, that needs a key which Traficom emails to you.')
                : __('You are still the holder. Websites and email go on working.'))
            ->line(__('If you did not expect this, contact us straight away.'))
            ->action(__('Write to us'), route('support.create', ['locale' => app()->getLocale()]));
    }
}
