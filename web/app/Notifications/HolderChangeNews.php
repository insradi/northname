<?php

namespace App\Notifications;

use App\Models\HolderChange;
use App\Portfolio\HolderTexts;
use App\Support\Localization\LocaleFormat;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * About a change of holder (P66): the registry has sent the present holder a key (to them with their own link, and to the
 * account's owners, who need it), or the change has ended without a new holder.
 */
class HolderChangeNews extends Notification implements ShouldQueue
{
    use Queueable;

    public const KEY_SENT = 'key_sent';

    public const KEY_FOR_YOU = 'key_for_you';

    public const ENDED = 'ended';

    /**
     * @param  string  $kind  One of the constants above
     * @param  ?string  $link  The present holder's own page
     */
    public function __construct(
        public string $kind,
        public HolderChange $change,
        public ?string $link = null,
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
        $domain = $this->change->domain()->firstOrFail();
        $name = LocaleFormat::domain($domain->name);
        $holder = $this->change->contact()->firstOrFail()->displayName();
        $several = $this->change->getAttribute('domain_move_id') !== null;
        $page = route('account.domains.holder', $domain);

        return match ($this->kind) {
            self::KEY_FOR_YOU => (new MailMessage)
                ->subject(__('May :holder become the holder of :domain?', ['holder' => $holder, 'domain' => $name]))
                ->line(__('You are the holder of :domain. We have been asked to make :holder the holder instead.', ['domain' => $name, 'holder' => $holder]))
                ->line($several
                    ? __('For every .fi domain among those that moved, Traficom, the .fi registry, sends you an email with a “Holder transfer key”. If you agree, enter each key on the page below. The keys work for a month.')
                    : __('Traficom, the .fi registry, sends you an email with a “Holder transfer key”. If you agree, enter the key on the page below. It works for a month.'))
                ->action(__('Enter the key'), (string) $this->link)
                ->line(__('If you don’t agree, do nothing, and tell nobody the key: without it you stay the holder.')),
            self::KEY_SENT => (new MailMessage)
                ->subject(__('The present holder of :domain has a key for you', ['domain' => $name]))
                ->line(__('Traficom, the .fi registry, has emailed a key to the holder it has on record for :domain. It makes :holder the holder only with that key.', ['domain' => $name, 'holder' => $holder]))
                ->line(match (true) {
                    $several => __('Every .fi domain among those that moved has a key of its own. The present holder can enter them through a link we sent, or give them to you. They work for a month.'),
                    // Nobody asked for it: the domain came from another registrar, and only the registry knows its holder.
                    $this->change->getAttribute('requested_by') === null => __('That isn’t the holder you named when you moved the domain to us. Ask them for the key and enter it below, or cancel the change there. The key works for a month.'),
                    default => __('The present holder can enter it through a link we sent, or give it to you. It works for a month.'),
                })
                ->action(__('Enter the key'), $page),
            default => (new MailMessage)
                ->subject(__('The holder of :domain stays the same', ['domain' => $name]))
                ->line(__('We were to make :holder the holder of :domain.', ['holder' => $holder, 'domain' => $name]))
                ->line(HolderTexts::about($this->change))
                ->action(__('Open the domain'), route('account.domains.show', $domain)),
        };
    }
}
