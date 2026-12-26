<?php

namespace App\Notifications;

use App\Models\Account;
use App\Models\CustomerNotice;
use App\Models\CustomerNoticeDelivery;
use App\Notices\Audience;
use App\Support\Localization\LocaleFormat;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Symfony\Component\Mime\Email;

/**
 * A notice to every customer (P56): what staff wrote, in the reader's language, and why this mailbox gets it. Not queued:
 * App\Notices\NoticeSender sends one after the other and notes what became of each.
 */
class CustomerNoticeEmail extends Notification
{
    /** Domains a holder is told by name; the others are only counted. */
    private const NAMED = 5;

    /**
     * @param  ?CustomerNoticeDelivery  $delivery  Null for the copy staff send themselves
     */
    public function __construct(
        public CustomerNotice $notice,
        public ?CustomerNoticeDelivery $delivery = null,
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
        $text = $this->notice->text();

        return (new MailMessage)
            ->subject($text->subject)
            ->line($text->markdown())
            ->action(__('Read it on our site'), route('notices.show', ['locale' => app()->getLocale(), 'notice' => $this->notice->uuid]))
            ->line($this->why())
            ->withSymfonyMessage(function (Email $email): void {
                // Nobody's holiday note has to come back for each of them.
                $email->getHeaders()->addTextHeader('Auto-Submitted', 'auto-generated');
                $email->getHeaders()->addTextHeader('X-Auto-Response-Suppress', 'OOF, AutoReply');
            });
    }

    /**
     * Somebody who asks themselves why we write should find the answer here.
     */
    private function why(): string
    {
        $always = __('We send emails like this only when they matter for your contract or your domains, so there is nothing to unsubscribe from.');

        if ($this->delivery === null) {
            return $always;
        }

        if ($this->delivery->user_id === null) {
            $names = $this->heldDomains();
            $shown = implode(', ', array_map(LocaleFormat::domain(...), array_slice($names, 0, self::NAMED)));

            return trans_choice(
                'You get this because you are the holder of :domains, which is registered through :brand.|You get this because you are the holder of :domains, which are registered through :brand.',
                count($names),
                ['domains' => count($names) > self::NAMED ? __(':list and :last', ['list' => $shown, 'last' => trans_choice(':count more|:count more', count($names) - self::NAMED)]) : $shown],
            ).' '.$always;
        }

        $accounts = Account::query()
            ->whereIn('id', CustomerNoticeDelivery::query()->where('customer_notice_id', $this->notice->id)->where('email', $this->delivery->email)->select('account_id'))
            ->orderBy('name')
            ->pluck('name')
            ->all();

        return trans_choice(
            'You get this because you look after the account :accounts at :brand.|You get this because you look after the accounts :accounts at :brand.',
            count($accounts),
            ['accounts' => implode(', ', $accounts)],
        ).' '.$always;
    }

    /**
     * @return list<string>
     */
    private function heldDomains(): array
    {
        $account = $this->delivery?->account;

        return $account === null ? [] : (Audience::held($account, $this->notice)[$this->delivery->email ?? ''] ?? []);
    }
}
