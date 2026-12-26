<?php

namespace App\Mail;

use Illuminate\Mail\Events\MessageSending;

/**
 * Notes the notification and language of each message as Laravel hands it over (P44). While a notification is sent,
 * Laravel runs in the recipient's language, so the current locale is the email's.
 */
final class RecordMailContext
{
    public function __construct(private readonly MailContext $context) {}

    public function handle(MessageSending $event): void
    {
        $notification = $event->data['__laravel_notification'] ?? null;

        $this->context->remember($event->message, is_string($notification) ? $notification : null, app()->getLocale());
    }
}
