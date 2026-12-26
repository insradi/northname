<?php

namespace App\Monitoring;

use App\Support\Brand;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * A monitoring alert by email (P04), to Settings → Email → "Monitoring alerts to". For staff, so English like the
 * admin. Never queued: an alert that the queue workers are down must not wait in their queue.
 */
class MonitoringAlert extends Notification
{
    public const FAILING = 'failing';

    public const REMINDER = 'reminder';

    public const RESOLVED = 'resolved';

    public const TEST = 'test';

    public function __construct(
        public string $kind,
        public string $check,
        public string $message,
        public ?string $since = null,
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
        $where = 'Server server.'.Brand::domain().', environment '.app()->environment().'.';

        $message = (new MailMessage)->subject(match ($this->kind) {
            self::FAILING => '[Northname] Problem: '.$this->check,
            self::REMINDER => '[Northname] Still a problem: '.$this->check,
            self::RESOLVED => '[Northname] Resolved: '.$this->check,
            default => '[Northname] Test alert',
        });

        if ($this->kind === self::TEST) {
            return $message
                ->line('This is a test of Northname\'s monitoring alerts. If you read this, alerts reach you.')
                ->line($this->message)
                ->line($where)
                ->action('Open monitoring', url('/admin/monitoring'));
        }

        $message->line(match ($this->kind) {
            self::FAILING => $this->check.' is failing:',
            self::REMINDER => $this->check.' is still failing:',
            default => $this->check.' is fine again:',
        })->line($this->message);

        if ($this->since !== null) {
            $message->line(($this->kind === self::RESOLVED ? 'It had been failing since ' : 'Failing since ').$this->since.' UTC.');
        }

        return $message->line($where)->action('Open monitoring', url('/admin/monitoring'));
    }
}
