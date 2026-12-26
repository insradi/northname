<?php

namespace App\Notifications;

use App\Support\Localization\LocaleFormat;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * We soon stop watching names (P65), all of the reader's in one email: a watch ends after a year unless they go on with it.
 */
class WatchesEnding extends Notification implements ShouldQueue
{
    use Queueable;

    /**
     * @param  list<array{name: string, ends_at: string}>  $names  At least one
     * @param  int  $watch  One of them: its account is the one the link opens
     */
    public function __construct(public array $names, public int $watch) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $first = $this->names[0];
        $message = new MailMessage;

        if (count($this->names) === 1) {
            $message->subject(__('We soon stop watching :domain', ['domain' => LocaleFormat::domain($first['name'])]))
                ->line(__('You asked us to watch :domain. We stop on :date, unless you want us to go on.', ['domain' => LocaleFormat::domain($first['name']), 'date' => self::date($first['ends_at'])]));
        } else {
            $message->subject(trans_choice('We soon stop watching :count name|We soon stop watching :count names', count($this->names)))
                ->line(__('You asked us to watch these names. We stop on the day beside each, unless you want us to go on:'));

            foreach ($this->names as $name) {
                $message->line(LocaleFormat::domain($name['name']).': '.self::date($name['ends_at']));
            }
        }

        return $message
            ->action(__('Choose which to go on with'), route('account.watched-names', ['watch' => $this->watch]))
            ->line(__('If you do nothing, you hear no more about them.'));
    }

    private static function date(string $at): string
    {
        return LocaleFormat::date(CarbonImmutable::parse($at));
    }
}
