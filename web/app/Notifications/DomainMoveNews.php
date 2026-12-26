<?php

namespace App\Notifications;

use App\Models\DomainMove;
use App\Portfolio\DomainMoves;
use App\Support\Localization\LocaleFormat;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * To the owners and technical members of an account that gives domains away (P66): that somebody has offered them, while it
 * can still be stopped, and how it ended. One for all the domains of the move.
 */
class DomainMoveNews extends Notification implements ShouldQueue
{
    use Queueable;

    public const STARTED = 'started';

    public const ACCEPTED = 'accepted';

    public const DECLINED = 'declined';

    public const CANCELLED = 'cancelled';

    public const EXPIRED = 'expired';

    /**
     * @param  string  $kind  One of the constants above
     */
    public function __construct(public string $kind, public DomainMove $move) {}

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
        $count = count($names);
        $list = implode(', ', array_slice($names, 0, 50)).($count > 50 ? ' …' : '');
        $to = (string) ($this->move->to_email ?? '?');
        $message = new MailMessage;

        match ($this->kind) {
            self::STARTED => $message
                ->subject(trans_choice('Security alert: a domain is to move to another account|Security alert: :count domains are to move to another account', $count, ['count' => $count]))
                ->line(__(':name has offered :domains to :email.', ['name' => $this->move->startedBy()->first()->name ?? '?', 'domains' => $list, 'email' => $to]))
                ->line(__('Once they accept, the domains are theirs, and only they can give them back.'))
                ->line(__('If you did not expect this, call it off now and change your password.')),
            self::ACCEPTED => $message
                ->subject(trans_choice('Security alert: a domain has moved to another account|Security alert: :count domains have moved to another account', $count, ['count' => $count]))
                ->line(__(':email has taken over :domains.', ['email' => $to, 'domains' => $list]))
                ->line($this->move->new_holder === true
                    ? __('They have named a new holder. For a .fi domain, Traficom emails a key to the present holder, and the holder changes only with that key.')
                    : __('The holder stays the same.'))
                ->line(__('If you did not expect this, contact us straight away.')),
            self::DECLINED => $message
                ->subject(__('Your offer of domains was turned down'))
                ->line(__(':email doesn’t want :domains. They stay in your account.', ['email' => $to, 'domains' => $list])),
            self::EXPIRED => $message
                ->subject(__('Your offer of domains has run out'))
                ->line(__(':email didn’t answer by :date, so :domains stay in your account. You can offer them again.', [
                    'email' => $to,
                    'date' => $this->move->expires_at === null ? '–' : LocaleFormat::date($this->move->expires_at),
                    'domains' => $list,
                ])),
            default => $message
                ->subject(__('Your offer of domains was called off'))
                ->line(__(':domains stay in your account. :email can’t take them any more.', ['domains' => $list, 'email' => $to])),
        };

        return $message->action($this->kind === self::STARTED ? __('See it or call it off') : __('See the move'), route('account.moves.show', $this->move));
    }
}
