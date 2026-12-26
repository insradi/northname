<?php

namespace App\Mail;

use Symfony\Component\Mime\RawMessage;
use WeakMap;

/**
 * What Laravel knew about a message when it was about to send it (P44): which notification it came from and in which
 * language. The transport underneath only sees the finished message, so RecordMailContext notes these here and
 * GuardedTransport reads them back for the mail log. Kept in memory for the message's lifetime only.
 */
final class MailContext
{
    /** @var WeakMap<RawMessage, array{notification: ?string, locale: string}> */
    private WeakMap $messages;

    public function __construct()
    {
        $this->messages = new WeakMap;
    }

    public function remember(RawMessage $message, ?string $notification, string $locale): void
    {
        $this->messages[$message] = ['notification' => $notification, 'locale' => $locale];
    }

    /**
     * @return array{notification: ?string, locale: ?string}
     */
    public function of(RawMessage $message): array
    {
        return $this->messages[$message] ?? ['notification' => null, 'locale' => null];
    }
}
