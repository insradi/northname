<?php

namespace App\StaffMail;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * The headlines of what waits in the admin (P56, StaffMail), for one staff member. English, like the admin.
 */
class AdminNews extends Notification implements ShouldQueue
{
    use Queueable;

    private const MOST = 20;

    /**
     * @param  list<array{title: string, at: string}>  $news
     */
    public function __construct(public array $news) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $count = count($this->news);
        $message = (new MailMessage)
            ->subject('[Northname] '.($count === 1 ? $this->news[0]['title'] : "{$count} things in the admin"))
            ->line($count === 1 ? 'This waits in the admin:' : 'These wait in the admin:');

        foreach (array_slice($this->news, 0, self::MOST) as $one) {
            $message->line("{$one['at']} UTC: {$one['title']}");
        }

        if ($count > self::MOST) {
            $message->line('And '.($count - self::MOST).' more.');
        }

        return $message
            ->action('Open the admin', url('/admin'))
            ->line('Only the headlines are sent. Who gets these emails: Security → Staff in the admin.');
    }
}
