<?php

namespace App\Notifications;

use App\Models\DelayedChange;
use App\Security\ChangeDelay;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * To the owners and whoever asked, when a waiting change is cancelled or can't be made when its time comes (P49). A
 * change that goes ahead needs no email of its own: the change itself sends the usual alert.
 */
class DelayedChangeClosed extends Notification implements ShouldQueue
{
    use Queueable;

    public const CANCELLED = 'cancelled';

    public const FAILED = 'failed';

    public function __construct(
        public DelayedChange $change,
        public string $outcome,
        public ?string $by = null,
        public ?string $reason = null,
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
        $account = $this->change->account()->firstOrFail();
        $what = ChangeDelay::describe($this->change);

        if ($this->outcome === self::CANCELLED) {
            return (new MailMessage)
                ->subject(__('A waiting change to :account was cancelled', ['account' => $account->name]))
                ->line(__(':name cancelled this change, so it will not be made: :change.', ['name' => $this->by ?? '?', 'change' => $what]))
                ->action(__('Open your account'), route('account'));
        }

        return (new MailMessage)
            ->subject(__('A waiting change to :account could not be made', ['account' => $account->name]))
            ->line(__('This change could not be made when its time came: :change.', ['change' => $what]))
            ->line(__('Reason: :reason', ['reason' => $this->reason ?? '?']))
            ->action(__('Open your account'), route('account'));
    }
}
