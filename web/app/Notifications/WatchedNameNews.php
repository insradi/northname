<?php

namespace App\Notifications;

use App\Enums\PriceAction;
use App\Enums\WatchNews;
use App\Models\NameWatch;
use App\Models\Tld;
use App\NameWatch\NameLookup;
use App\NameWatch\WatchTexts;
use App\Pricing\PriceQuoter;
use App\Support\Localization\LocaleFormat;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Something happened to a name the reader has us watch (P65): it expired, was given up, is being deleted, or is free, with
 * a link to register it. The facts are those of the look that saw it, so a queued email says what was true then.
 */
class WatchedNameNews extends Notification implements ShouldQueue
{
    use Queueable;

    /**
     * @param  int  $watch  Its page is the one the link opens
     * @param  string  $domain  ASCII
     * @param  CarbonImmutable|null  $day  When it expired, or until when it is registered now that it was kept
     * @param  bool  $toTheMinute  The registry goes by the minute, in Finnish time (.fi)
     */
    public function __construct(
        public WatchNews $news,
        public int $watch,
        public string $domain,
        public int $tldId,
        public ?CarbonImmutable $day = null,
        public ?CarbonImmutable $freeFrom = null,
        public bool $toTheMinute = false,
        public bool $premium = false,
    ) {}

    public static function about(NameWatch $watch, WatchNews $news): self
    {
        return new self(
            $news,
            $watch->id,
            $watch->domain,
            (int) $watch->getAttribute('tld_id'),
            $watch->expires_at,
            $watch->free_from,
            WatchTexts::toTheMinute($watch),
            $watch->premium,
        );
    }

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $name = LocaleFormat::domain($this->domain);

        if ($this->news === WatchNews::Free) {
            return $this->free($name);
        }

        $message = match ($this->news) {
            WatchNews::Expired => $this->expired($name),
            WatchNews::Redemption => (new MailMessage)
                ->subject(__(':domain may become free', ['domain' => $name]))
                ->line(__(':domain wasn’t renewed in time, and its registrar has given it up.', ['domain' => $name]))
                ->line(__('For about a month only its old holder can bring it back. If that doesn’t happen, the registry deletes it, which takes about five days more.')),
            WatchNews::Deleting => (new MailMessage)
                ->subject(__(':domain is being deleted', ['domain' => $name]))
                ->line(__('The registry is deleting :domain, and nobody can bring it back any more.', ['domain' => $name]))
                ->line(__('It usually becomes free within a week. We look every hour now, and write to you as soon as it can be registered.')),
            WatchNews::Kept => (new MailMessage)
                ->subject(__(':domain stays taken', ['domain' => $name]))
                ->line(__('We wrote that :domain might become free. It won’t for now: its holder has kept it, or somebody else has registered it.', ['domain' => $name]))
                ->line($this->day === null
                    ? __('We go on watching it for you.')
                    : __('It is registered until :date. We go on watching it for you.', ['date' => $this->date($this->day)])),
        };

        return $message
            ->action(__('See the names you watch'), route('account.watched-names', ['watch' => $this->watch]))
            ->line(__('You get this email because you asked us to watch the name. You can stop on the same page.'));
    }

    private function expired(string $name): MailMessage
    {
        return (new MailMessage)
            ->subject(__(':domain, which you watch, has expired', ['domain' => $name]))
            ->line($this->day === null
                ? __('The registration of :domain has run out.', ['domain' => $name])
                : __('The registration of :domain ran out on :date.', ['domain' => $name, 'date' => $this->date($this->day)]))
            ->line($this->freeFrom === null
                ? __('Its holder can usually still renew it for some weeks. After that the registry first keeps it for its old holder, for about a month, before it deletes it.')
                : __('Its holder can renew it until :time. If nobody does, anyone can register it after that. We look at that moment, and write to you if it is free.', ['time' => WatchTexts::freeFrom($this->freeFrom, $this->toTheMinute)]));
    }

    private function free(string $name): MailMessage
    {
        $message = (new MailMessage)
            ->subject(__(':domain is free', ['domain' => $name]))
            ->line(__(':domain, which you asked us to watch, can be registered now.', ['domain' => $name]));

        if ($this->premium) {
            $message->line(__('The registry asks a special price for this name. Write to us, and we find out how much.'))
                ->action(__('Write to us'), route('support.create', ['locale' => app()->getLocale()]));
        } else {
            $price = $this->price();

            if ($price !== null) {
                $message->line($price);
            }

            $message->line(__('Others may be waiting for it too, and whoever registers it first gets it.'))
                ->action(__('Register :domain', ['domain' => $name]), route('home', ['locale' => app()->getLocale(), 'q' => $name]).'#search');
        }

        return $message->line(__('Our watch on this name ends here. If somebody else gets it, you can have us watch it again.'));
    }

    /**
     * What it costs, always with the price of the years after the first (P72).
     */
    private function price(): ?string
    {
        $tld = Tld::query()->find($this->tldId);
        $prices = app(PriceQuoter::class);
        $first = $tld === null ? null : $prices->quote($tld, PriceAction::Register, 1);
        $later = $tld === null ? null : $prices->quote($tld, PriceAction::Renew, 1);

        return $first === null || $later === null ? null : __('The first year costs :price and each year after that :renewal, at today’s prices.', [
            'price' => LocaleFormat::money($first->priceCents),
            'renewal' => LocaleFormat::money($later->priceCents),
        ]);
    }

    private function date(CarbonImmutable $at): string
    {
        return LocaleFormat::date($this->toTheMinute ? $at->setTimezone(NameLookup::FINNISH) : $at);
    }
}
