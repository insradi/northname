<?php

namespace App\Helpdesk\Inbound;

use ValueError;

/**
 * One part of an email as it arrived (RFC 5322 and MIME): its headers and its body, with what reading a support reply
 * needs, the parts of a multipart message and the text of a text part in UTF-8. Deliberately small; anything it can't
 * read is left out rather than guessed at.
 */
final class MimePart
{
    /** People's emails have parts within parts three or four deep. A thousand deep, one email would keep the server busy (P51). */
    private const DEEPEST = 10;

    /**
     * @param  array<string, list<string>>  $headers  Lower-case name => values, unfolded, not decoded
     */
    private function __construct(
        private readonly array $headers,
        private readonly string $body,
        private readonly int $depth,
    ) {}

    public static function parse(string $raw, int $depth = 0): self
    {
        $raw = str_replace(["\r\n", "\r"], "\n", $raw);

        // An mbox "From " line before the headers (some delivery agents add one).
        if (str_starts_with($raw, 'From ')) {
            $raw = (string) substr($raw, (int) strpos($raw."\n", "\n") + 1);
        }

        if (str_starts_with($raw, "\n")) {
            return new self([], (string) substr($raw, 1), $depth);
        }

        $end = strpos($raw, "\n\n");
        $head = $end === false ? $raw : substr($raw, 0, $end);
        $body = $end === false ? '' : substr($raw, $end + 2);
        $lines = [];

        foreach (explode("\n", $head) as $line) {
            // A folded line continues the header above it.
            if ($lines !== [] && (str_starts_with($line, ' ') || str_starts_with($line, "\t"))) {
                $lines[count($lines) - 1] .= ' '.trim($line);

                continue;
            }

            $lines[] = $line;
        }

        $headers = [];

        foreach ($lines as $line) {
            $colon = strpos($line, ':');

            if ($colon !== false && $colon > 0) {
                $headers[strtolower(trim(substr($line, 0, $colon)))][] = trim(substr($line, $colon + 1));
            }
        }

        return new self($headers, $body, $depth);
    }

    /**
     * The header's first value as it came, or null.
     */
    public function header(string $name): ?string
    {
        return $this->headers[strtolower($name)][0] ?? null;
    }

    /**
     * @return list<string>
     */
    public function headers(string $name): array
    {
        return $this->headers[strtolower($name)] ?? [];
    }

    public function has(string $name): bool
    {
        return isset($this->headers[strtolower($name)]);
    }

    /**
     * The header's first value in UTF-8, encoded words (=?utf-8?q?...?=) decoded.
     */
    public function decoded(string $name): string
    {
        $value = $this->header($name);

        return $value === null ? '' : trim(mb_decode_mimeheader($value));
    }

    /**
     * "text/plain", "multipart/alternative" and so on, lower case; text/plain when the part doesn't say.
     */
    public function mimeType(): string
    {
        $type = strtolower(trim(explode(';', (string) $this->header('content-type'))[0]));

        return $type === '' ? 'text/plain' : $type;
    }

    /**
     * A parameter of a header such as Content-Type's boundary or charset.
     */
    public function parameter(string $header, string $name): ?string
    {
        $value = $this->header($header);

        if ($value === null) {
            return null;
        }

        $pattern = '/(?:^|;)\s*'.preg_quote($name, '/').'(\*)?\s*=\s*(?:"((?:[^"\\\\]|\\\\.)*)"|([^;\s]+))/i';

        if (preg_match($pattern, $value, $match) !== 1) {
            return null;
        }

        $quoted = $match[2] ?? '';
        $found = $quoted !== '' ? stripslashes($quoted) : ($match[3] ?? '');

        // RFC 2231: charset'language'percent-encoded
        if (($match[1] ?? '') === '*' && substr_count($found, "'") >= 2) {
            $pieces = explode("'", $found, 3);

            return self::utf8(rawurldecode($pieces[2] ?? ''), $pieces[0] === '' ? 'utf-8' : $pieces[0]);
        }

        return $found;
    }

    public function isMultipart(): bool
    {
        return str_starts_with($this->mimeType(), 'multipart/');
    }

    /**
     * Sent as an attachment, rather than as the message's own text.
     */
    public function isAttachment(): bool
    {
        $disposition = strtolower(trim(explode(';', (string) $this->header('content-disposition'))[0]));

        return $disposition === 'attachment'
            || ($disposition !== 'inline' && ($this->parameter('content-disposition', 'filename') !== null || $this->parameter('content-type', 'name') !== null));
    }

    /**
     * The parts of a multipart part, in order.
     *
     * @return list<self>
     */
    public function parts(): array
    {
        $boundary = $this->parameter('content-type', 'boundary');

        if (! $this->isMultipart() || $boundary === null || $boundary === '' || $this->depth >= self::DEEPEST) {
            return [];
        }

        $delimiter = '--'.$boundary;
        $parts = [];
        $current = null;

        foreach (explode("\n", $this->body) as $line) {
            $trimmed = rtrim($line);

            if ($trimmed === $delimiter.'--') {
                break;
            }

            if ($trimmed === $delimiter) {
                if ($current !== null) {
                    $parts[] = self::parse(implode("\n", $current), $this->depth + 1);
                }

                $current = [];

                continue;
            }

            if ($current !== null) {
                $current[] = $line;
            }
        }

        if ($current !== null) {
            $parts[] = self::parse(implode("\n", $current), $this->depth + 1);
        }

        return $parts;
    }

    /**
     * The body of a text part, decoded (base64, quoted-printable) and in UTF-8.
     */
    public function text(): string
    {
        $encoding = strtolower(trim((string) $this->header('content-transfer-encoding')));
        $body = match ($encoding) {
            'base64' => (string) base64_decode((string) preg_replace('/\s+/', '', $this->body)),
            'quoted-printable' => quoted_printable_decode($this->body),
            default => $this->body,
        };

        return self::utf8($body, $this->parameter('content-type', 'charset') ?? 'utf-8');
    }

    private static function utf8(string $text, string $charset): string
    {
        $charset = strtolower(trim($charset));

        if (in_array($charset, ['utf-8', 'utf8', 'us-ascii', 'ascii', ''], true)) {
            return mb_scrub($text, 'UTF-8');
        }

        try {
            return (string) mb_convert_encoding($text, 'UTF-8', $charset);
        } catch (ValueError) {
            // A character set PHP doesn't know: keep what reads as UTF-8.
            return mb_scrub($text, 'UTF-8');
        }
    }
}
