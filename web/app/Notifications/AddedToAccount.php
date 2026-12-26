<?php

namespace App\Notifications;

use App\Enums\AccountRole;
use App\Models\Account;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Someone was added to a Northname account by one of its owners (P40). Sent in the new member's own language, so they
 * are never in an account without knowing.
 */
class AddedToAccount extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public Account $account,
        public User $addedBy,
        public AccountRole $role,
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
        return (new MailMessage)
            ->subject(__('You were added to the :brand account :account', ['account' => $this->account->name]))
            ->line(__(':name added you to the account :account as :role.', [
                'name' => $this->addedBy->name,
                'account' => $this->account->name,
                'role' => $this->role->label(),
            ]))
            ->line(__('You can switch to it in your :brand account. If you did not expect this, you can leave the account there.'))
            ->action(__('Open your account'), route('account'));
    }
}
