<?php

namespace App\Notifications;

use App\Models\AccountRecovery;
use App\Models\User;
use App\Security\SecurityLinks;
use App\Support\Localization\LocaleFormat;
use Carbon\CarbonInterface;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * To the customer and everyone in their accounts when staff start removing the customer's two-factor authentication
 * (P49): when it will happen, and each person's own link to stop it.
 */
class AccountRecoveryStarted extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public AccountRecovery $recovery) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $customer = $this->recovery->user()->firstOrFail();
        $completesAt = $this->recovery->getAttribute('completes_at');

        $message = (new MailMessage)
            ->subject(__('Two-factor authentication is about to be removed from :email', ['email' => $customer->email]))
            ->line(__(':brand support has been asked to remove two-factor authentication from the sign-in :email, because its second factor was lost.', ['email' => $customer->email]))
            ->line(__('It will be removed on :date unless someone cancels the request before then.', [
                'date' => $completesAt instanceof CarbonInterface ? LocaleFormat::dateTime($completesAt) : '?',
            ]))
            ->line(__('If you did not expect this, cancel it now and contact us.'));

        return $notifiable instanceof User
            ? $message->action(__('Cancel the request'), SecurityLinks::recovery($this->recovery, $notifiable))
            : $message;
    }
}
