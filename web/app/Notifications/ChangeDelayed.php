<?php

namespace App\Notifications;

use App\Models\DelayedChange;
use App\Models\User;
use App\Security\ChangeDelay;
use App\Security\SecurityLinks;
use App\Support\Localization\LocaleFormat;
use Carbon\CarbonInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * To each owner when a change is held by the account's change delay (P49): what it is, who asked, when it goes
 * ahead, and the owner's own links to cancel it or confirm it.
 */
class ChangeDelayed extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public DelayedChange $change) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $change = $this->change->refresh();
        $account = $change->account()->firstOrFail();
        $effective = $change->getAttribute('effective_at');
        $requester = $change->requestedBy()->first();

        $message = (new MailMessage)
            ->subject(__('A change to :account is waiting for the owners', ['account' => $account->name]))
            ->line(__(':name asked for this change: :change.', [
                'name' => $requester === null ? '?' : $requester->name,
                'change' => ChangeDelay::describe($change),
            ]))
            ->line(__('It goes ahead on :date unless an owner cancels it, or sooner once every owner has confirmed it.', [
                'date' => $effective instanceof CarbonInterface ? LocaleFormat::dateTime($effective) : '?',
            ]));

        if (! $notifiable instanceof User) {
            return $message;
        }

        return $message
            ->action(__('Cancel the change'), SecurityLinks::delayedChange($change, 'cancel', $notifiable))
            ->line(__('If you expected it, confirm it here: :url', ['url' => SecurityLinks::delayedChange($change, 'confirm', $notifiable)]));
    }
}
