<?php

namespace App\Helpdesk\Inbound;

/**
 * An email that reached the support address (P58; P62 delivers them), read for what the support desk needs: who sent
 * it and to whom, its subject and IDs, its text, how many attachments it had, and whether a machine sent it (an
 * out-of-office reply, a bounce, a mailing list), which nobody answers.
 */
final class InboundEmail
{
    /**
     * @param  list<string>  $recipients  Lower case, from To, Cc and the delivery headers
     * @param  list<string>  $references  Message-IDs it answers (In-Reply-To, References)
     */
    private function __construct(
        public readonly ?string $from,
        public readonly string $fromName,
        public readonly array $recipients,
        public readonly string $subject,
        public readonly ?string $messageId,
        public readonly array $references,
        public readonly string $text,
        public readonly int $attachments,
        public readonly bool $automatic,
    ) {}

    public static function parse(string $raw): self
    {
        $message = MimePart::parse($raw);
        $attachments = 0;
        $text = self::body($message, $attachments) ?? '';
        [$from, $fromName] = self::sender($message->decoded('from'));

        $recipients = [];

        foreach (['to', 'cc', 'delivered-to', 'x-original-to', 'envelope-to'] as $header) {
            foreach ($message->headers($header) as $value) {
                $recipients = [...$recipients, ...self::addresses($value)];
            }
        }

        return new self(
            $from,
            $fromName,
            array_values(array_unique($recipients)),
            $message->decoded('subject'),
            self::ids((string) $message->header('message-id'))[0] ?? null,
            array_values(array_unique([...self::ids((string) $message->header('in-reply-to')), ...self::ids((string) $message->header('references'))])),
            self::tidy($text),
            $attachments,
            self::automatic($message, $from),
        );
    }

    /**
     * The text of the message: the plain part of an alternative, else the HTML one as text; in a mixed message the
     * first part that has text. Everything else counts as an attachment, except pictures inside an HTML message.
     */
    private static function body(MimePart $part, int &$attachments): ?string
    {
        $type = $part->mimeType();

        if ($part->isMultipart()) {
            $children = $part->parts();

            if ($type === 'multipart/alternative') {
                $chosen = null;

                foreach (['text/plain', 'text/html'] as $wanted) {
                    foreach ($children as $child) {
                        if ($chosen === null && $child->mimeType() === $wanted && ! $child->isAttachment()) {
                            $chosen = $child;
                        }
                    }
                }

                $chosen ??= $children[0] ?? null;

                return $chosen === null ? null : self::body($chosen, $attachments);
            }

            $text = null;

            foreach ($children as $child) {
                if ($text === null && ! $child->isAttachment()) {
                    $text = self::body($child, $attachments);

                    if ($text !== null) {
                        continue;
                    }
                }

                // Pictures inside an HTML message (multipart/related) are its logos and signatures, not attachments.
                if ($type !== 'multipart/related' || $child->isAttachment()) {
                    $attachments += self::count($child);
                }
            }

            return $text;
        }

        if ($part->isAttachment()) {
            $attachments++;

            return null;
        }

        return match ($type) {
            'text/plain' => $part->text(),
            'text/html' => self::htmlText($part->text()),
            default => null,
        };
    }

    /**
     * How many files a part carries (a multipart part may hold several).
     */
    private static function count(MimePart $part): int
    {
        if (! $part->isMultipart()) {
            return 1;
        }

        $count = 0;

        foreach ($part->parts() as $child) {
            $count += self::count($child);
        }

        return $count;
    }

    /**
     * An HTML message as text, without the history quoted below it.
     */
    private static function htmlText(string $html): string
    {
        $html = (string) preg_replace('~<(script|style|head|title)\b[^>]*>.*?</\1\s*>~is', '', $html);

        // Quoted history: Gmail, Outlook and Apple Mail put it in these. Everything from there on is dropped.
        $html = (string) preg_replace('~<(blockquote\b|div[^>]+class="[^"]*gmail_quote|div[^>]+id="(divRplyFwdMsg|appendonsend)").*$~is', '', $html);

        $html = (string) preg_replace('~<br\s*/?>~i', "\n", $html);
        $html = (string) preg_replace('~</(p|div|li|tr|h[1-6]|table|ul|ol|blockquote)\s*>~i', "\n", $html);

        return html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    /**
     * Line ends and trailing spaces evened out, and no more than one empty line in a row.
     */
    private static function tidy(string $text): string
    {
        $text = str_replace(["\r\n", "\r", "\u{00A0}"], ["\n", "\n", ' '], $text);
        $lines = array_map('rtrim', explode("\n", $text));

        return trim((string) preg_replace("/\n{3,}/", "\n\n", implode("\n", $lines)));
    }

    /**
     * @return array{0: ?string, 1: string} The address in lower case, and the name before it
     */
    private static function sender(string $from): array
    {
        $address = self::addresses($from)[0] ?? null;
        $name = trim((string) preg_replace('/<[^>]*>/', '', $from), " \t\"'");

        return [$address, $name === $address || str_contains($name, '@') ? '' : $name];
    }

    /**
     * @return list<string>
     */
    private static function addresses(string $value): array
    {
        preg_match_all('/[A-Za-z0-9.!#$%&\'*+\/=?^_`{|}~-]+@[A-Za-z0-9](?:[A-Za-z0-9-]*[A-Za-z0-9])?(?:\.[A-Za-z0-9](?:[A-Za-z0-9-]*[A-Za-z0-9])?)+/', $value, $matches);

        return array_map(fn (string $address): string => mb_strtolower($address), $matches[0]);
    }

    /**
     * @return list<string>
     */
    private static function ids(string $value): array
    {
        preg_match_all('/<([^<>\s]+)>/', $value, $matches);

        return $matches[1];
    }

    /**
     * Sent by a machine: an automatic reply (RFC 3834), a delivery report, a mailing list or bulk mail, or nobody.
     * Answering those would only start a loop.
     */
    private static function automatic(MimePart $message, ?string $from): bool
    {
        $submitted = strtolower(trim((string) $message->header('auto-submitted')));
        $precedence = strtolower(trim((string) $message->header('precedence')));
        $returnPath = trim((string) $message->header('return-path'));

        return $from === null
            || ($submitted !== '' && $submitted !== 'no')
            || $message->has('x-autoreply') || $message->has('x-autorespond') || $message->has('x-autoresponder')
            || in_array($precedence, ['bulk', 'junk', 'list', 'auto_reply'], true)
            || $message->has('list-id') || $message->has('list-unsubscribe')
            || $returnPath === '<>'
            || $message->mimeType() === 'multipart/report'
            || preg_match('/^(mailer-daemon|postmaster|no-?reply|do-?not-?reply)@/i', $from) === 1;
    }
}
