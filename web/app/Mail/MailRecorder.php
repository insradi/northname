<?php

namespace App\Mail;

use App\Enums\MailStatus;
use App\Models\MailLog;
use App\Models\User;
use Illuminate\Support\Str;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\RawMessage;
use Throwable;

/**
 * Writes the mail log (P44): one row per message, whatever became of it. Never the body: only who it went to, the
 * subject, which notification it was and what the transport answered.
 */
final class MailRecorder
{
    public function __construct(private readonly MailContext $context) {}

    /**
     * @param  list<string>  $recipients
     */
    public function record(RawMessage $message, array $recipients, string $mailer, MailStatus $status, ?SentMessage $sent = null, ?Throwable $error = null): MailLog
    {
        $context = $this->context->of($message);

        return MailLog::create([
            'user_id' => $recipients === [] ? null : User::query()->where('email', $recipients[0])->value('id'),
            'recipient' => Str::limit(implode(', ', $recipients), 250, '…'),
            'subject' => Str::limit($message instanceof Email ? (string) $message->getSubject() : '', 250, '…'),
            'notification' => $context['notification'],
            'locale' => $context['locale'],
            'status' => $status,
            'mailer' => $mailer,
            'message_id' => $sent?->getMessageId(),
            'error' => $error === null ? null : self::safeError($error),
            'sent_at' => $status === MailStatus::Sent ? now() : null,
        ]);
    }

    /**
     * The transport's own words, without the account name some SMTP errors repeat.
     */
    public static function safeError(Throwable $error): string
    {
        $message = preg_replace('/(username|user) "[^"]*"/i', '$1 "…"', $error->getMessage()) ?? $error::class;

        return Str::limit(trim($message) === '' ? $error::class : $message, 1000, '…');
    }
}
