<?php

namespace App\Helpdesk;

use App\Models\SupportTicket;
use App\Settings\Groups\EmailSettings;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\HtmlString;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

/**
 * What every email of a support request shares (P58): one subject, so mail programs keep them together; the line to
 * reply above while replies come back by email (App\Helpdesk\Inbound\ReplyText cuts there); and the headers that send
 * a reply to the request's own address.
 */
final class SupportEmails
{
    /** The reply line in any language: our text between "##-" and "-##", which quoting mail programs keep. */
    public const MARKER = '/##-.*-##/u';

    /**
     * The same on every email of the request. Someone without an account chose their subject on a public form, so it
     * isn't repeated to the address they gave: nobody can have us send their words to someone else.
     */
    public static function subject(SupportTicket $ticket): string
    {
        return $ticket->isGuest()
            ? __('Support request :reference', ['reference' => $ticket->reference()])
            : __('Support request :reference: :subject', ['reference' => $ticket->reference(), 'subject' => $ticket->subject]);
    }

    /**
     * An email of the request, started: the subject, the reply line and the headers. An acknowledgement is an
     * automatic reply (RFC 3834), which other auto-responders leave alone; an answer asks for no out-of-office replies.
     */
    public static function message(SupportTicket $ticket, bool $automatic): MailMessage
    {
        $replyTo = ReplyAddress::for($ticket);
        $message = (new MailMessage)->subject(self::subject($ticket));

        if ($replyTo !== null) {
            $message->line(__('##- Write your reply above this line -##'));
        }

        return $message->withSymfonyMessage(function (Email $email) use ($replyTo, $automatic): void {
            if ($replyTo !== null) {
                // Replaces the general reply-to address: this one finds the request.
                $email->replyTo(new Address($replyTo, app(EmailSettings::class)->fromName()));
            }

            $headers = $email->getHeaders();

            if ($automatic) {
                $headers->addTextHeader('Auto-Submitted', 'auto-replied');
                $headers->addTextHeader('X-Auto-Response-Suppress', 'All');
            } else {
                $headers->addTextHeader('X-Auto-Response-Suppress', 'OOF, AutoReply');
            }
        });
    }

    /**
     * Text somebody wrote, as email paragraphs: one per block, its line breaks kept. Escaped here, so it is shown as
     * written: no HTML, and no Markdown either, which could hide where a link leads.
     *
     * @return list<HtmlString>
     */
    public static function paragraphs(string $text): array
    {
        $paragraphs = [];

        foreach (preg_split('/\n[ \t]*\n/', str_replace(["\r\n", "\r"], "\n", trim($text))) ?: [] as $block) {
            $lines = array_filter(array_map('trim', explode("\n", $block)), fn (string $line): bool => $line !== '');

            if ($lines !== []) {
                // Two spaces before the line break: a line break in Markdown, which the email is made from.
                $paragraphs[] = new HtmlString(implode("  \n", array_map(self::plain(...), $lines)));
            }
        }

        return $paragraphs;
    }

    /**
     * One line for an email made from Markdown. A character written as its number is text to Markdown, never a mark.
     */
    private static function plain(string $line): string
    {
        $line = strtr(e($line), ['\\' => '&#92;', '`' => '&#96;', '*' => '&#42;', '_' => '&#95;', '[' => '&#91;', ']' => '&#93;', '~' => '&#126;', '|' => '&#124;']);

        // What makes a heading, a list or a rule at the start of a line.
        return (string) preg_replace_callback(
            '/^(?:#+|[-+=]+|\d+(?=[.)]))/',
            fn (array $mark): string => implode('', array_map(fn (string $character): string => '&#'.ord($character).';', str_split($mark[0]))),
            $line,
        );
    }
}
