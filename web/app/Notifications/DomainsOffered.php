<?php

namespace App\Notifications;

use App\Models\DomainMove;
use App\Portfolio\DomainMoves;
use App\Portfolio\MoveTexts;
use App\Support\Localization\LocaleFormat;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Somebody wants to give the reader domains (P66). They may have no account here yet, so it says how to get one: whoever
 * signs in with this address can answer.
 */
class DomainsOffered extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(public DomainMove $move) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $names = DomainMoves::names($this->move);
        $giver = MoveTexts::giver($this->move);
        $count = count($names);

        $message = (new MailMessage)
            ->subject(trans_choice(':name wants to give you a domain|:name wants to give you :count domains', $count, ['name' => $giver, 'count' => $count]))
            ->line(trans_choice(':name wants to move this domain from the account :account to yours:|:name wants to move these domains from the account :account to yours:', $count, ['name' => $giver, 'account' => $this->move->fromAccount()->firstOrFail()->name]))
            ->line(implode(', ', array_slice($names, 0, 50)).($count > 50 ? ' …' : ''));

        return $message
            ->line(__('It costs nothing, and websites and email go on working. Afterwards the domains are yours to look after and to renew.'))
            ->line(__('To answer, sign in at :brand with this email address, :email. If you have no account yet, create one with it first: that is free too.', ['email' => (string) $this->move->to_email]))
            ->action(__('See the offer'), route('account.moves.show', $this->move))
            ->line(__('The offer is good until :date. If you don’t know the sender, just leave it.', ['date' => $this->move->expires_at === null ? '–' : LocaleFormat::date($this->move->expires_at)]));
    }
}
