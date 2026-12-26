<?php

namespace App\Helpdesk\Inbound;

use App\Enums\SupportChannel;
use App\Helpdesk\ReplyAddress;
use App\Helpdesk\SupportDesk;
use App\Models\SupportMessage;
use App\Models\SupportTicket;
use App\Models\User;
use App\Settings\Groups\EmailSettings;

/**
 * Where email to the support address arrives (P58). The service box hands each message over as it came, raw (P62,
 * App\Mail\Inbound\ShopMail); this decides what it is:
 *
 * - a reply to a request: found by the token in the reply address (support+token@…), or by the request number in the
 *   subject when it comes from the customer's own address. From the customer, it joins the conversation; from anyone
 *   else, it is kept for staff only (a note), since the token alone doesn't make them the customer;
 *   An address counts only when it is really the sender's (SPF, DKIM or DMARC, as the box found): anybody can write
 *   anything after "From";
 * - a new request, otherwise, apart from every account like the public form's;
 * - nothing at all when a machine sent it (out-of-office replies, bounces, lists), when it is our own, or when it came
 *   before (same Message-ID).
 */
class SupportMailbox
{
    public const THREADED = 'threaded';

    public const HELD = 'held';

    public const OPENED = 'opened';

    public const IGNORED = 'ignored';

    public const DUPLICATE = 'duplicate';

    public function __construct(
        private readonly SupportDesk $desk,
        private readonly EmailSettings $email,
    ) {}

    /**
     * @param  string|null  $recipient  The envelope recipient, when the mail server gives it
     * @param  bool  $authentic  The sender's address is really theirs
     * @param  bool  $spam  It looks like spam, though not clearly enough to refuse it
     * @return string What was done with it: one of the constants above
     */
    public function receive(string $raw, ?string $recipient = null, bool $authentic = true, bool $spam = false): string
    {
        $email = InboundEmail::parse($raw);

        if ($email->automatic || $email->from === null || $this->isOurs($email->from)) {
            return self::IGNORED;
        }

        if ($email->messageId !== null && SupportMessage::query()->where('email_message_id', mb_substr($email->messageId, 0, 255))->exists()) {
            return self::DUPLICATE;
        }

        $body = ReplyText::extract($email->text);
        $addresses = $email->recipients;

        if ($recipient !== null) {
            $addresses[] = mb_strtolower(trim($recipient));
        }

        $ticket = ReplyAddress::ticketIn($addresses);

        if ($ticket !== null) {
            if (! $authentic || ! $this->isCustomer($ticket, $email->from)) {
                $this->desk->holdEmail($ticket, $email, $body);

                return self::HELD;
            }

            $this->reply($ticket, $email, $body);

            return self::THREADED;
        }

        // Without the token only the customer's own address counts: request numbers are easy to guess.
        $ticket = preg_match('/\bSR-\d{6,}\b/i', $email->subject, $match) === 1 ? SupportTicket::findByReference($match[0]) : null;

        if ($ticket !== null && $authentic && $this->isCustomer($ticket, $email->from)) {
            $this->reply($ticket, $email, $body);

            return self::THREADED;
        }

        $this->desk->openFromEmail($email, $body, acknowledge: $authentic && ! $spam, spam: $spam);

        return self::OPENED;
    }

    private function reply(SupportTicket $ticket, InboundEmail $email, string $body): void
    {
        $this->desk->customerReply(
            $ticket,
            $body,
            SupportChannel::Email,
            $this->member($ticket, (string) $email->from),
            $email->from,
            $email->messageId,
            $email->attachments,
        );
    }

    /**
     * The request's own address, or that of someone in its account.
     */
    private function isCustomer(SupportTicket $ticket, string $from): bool
    {
        return mb_strtolower($ticket->email) === $from || $this->member($ticket, $from) !== null;
    }

    private function member(SupportTicket $ticket, string $from): ?User
    {
        $account = $ticket->account()->first();

        // Email addresses compare without case: the database's collation ignores it.
        return $account?->users()->where('users.email', $from)->whereNull('users.closed_at')->first();
    }

    /**
     * Mail from our own addresses, which would only start a loop.
     */
    private function isOurs(string $from): bool
    {
        foreach ([$this->email->value('from_address'), $this->email->replyTo(), $this->email->supportAddress()] as $address) {
            if (is_string($address) && mb_strtolower(trim($address)) === $from) {
                return true;
            }
        }

        return false;
    }
}
