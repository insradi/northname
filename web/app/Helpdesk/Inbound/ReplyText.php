<?php

namespace App\Helpdesk\Inbound;

use App\Helpdesk\SupportEmails;

/**
 * What the customer wrote in an emailed reply, without the history their mail program quoted below it (P58). Our
 * emails carry a line to reply above (SupportEmails::MARKER), so the text is cut there first, then at the first sign
 * of a quote above it ("On … wrote:", Outlook's header block, "Original Message"). What still looks quoted at the end
 * goes too. When nothing would be left, the whole text is kept: better too much than nothing.
 */
final class ReplyText
{
    /** "On Wed, 30 Sep 2026 at 10:00, Northname <…> wrote:" and its Finnish, Swedish and other forms. */
    private const ATTRIBUTION = '/(\bwrote|\bkirjoitti|\bskrev\b.*|\bschrieb\b.*|a écrit|escribió|scrisse|schreef)\s*:\s*$/iu';

    /** The second half of an attribution that wrapped after the name: "support@northname.example>:". */
    private const ADDRESS_END = '/^\S+@\S+>\s*:\s*$/u';

    /** Where a two-line attribution starts: "On …", "Den …", or the weekday Finnish Gmail starts with ("ke 30.9.2026 …"). */
    private const ATTRIBUTION_START = '/^(On|Den|Am|Le|El|Il|Op|W|Em|(ma|ti|ke|to|pe|la|su)\.?)\s/iu';

    /** Separators above a quoted message: Outlook's line, "Original Message", and a From: line of a header block. */
    private const SEPARATORS = [
        '/^-{2,}\s*(Original Message|Alkuperäinen viesti|Ursprungligt meddelande|Ursprüngliche Nachricht|Message d\'origine)\s*-{2,}$/iu',
        '/^_{10,}$/',
    ];

    private const HEADER_FROM = '/^(From|Lähettäjä|Från|Von|De)\s*:\s*\S/iu';

    private const HEADER_SENT = '/^(Sent|Date|Lähetetty|Päivämäärä|Skickat|Datum|Gesendet|Envoyé)\s*:/iu';

    public static function extract(string $text): string
    {
        $text = trim(str_replace(["\r\n", "\r"], "\n", $text));
        $lines = explode("\n", $text);

        $marker = self::markerLine($lines);

        if ($marker !== null) {
            $lines = array_slice($lines, 0, $marker);
        }

        $quote = self::quoteStart($lines);

        if ($quote !== null) {
            $lines = array_slice($lines, 0, $quote);
        }

        $reply = trim(implode("\n", self::withoutQuotedEnd($lines)));

        return $reply === '' ? $text : $reply;
    }

    /**
     * @param  list<string>  $lines
     */
    private static function markerLine(array $lines): ?int
    {
        foreach ($lines as $index => $line) {
            if (preg_match(SupportEmails::MARKER, $line) === 1) {
                return $index;
            }
        }

        return null;
    }

    /**
     * The first line where a quote starts, as long as something is written above it.
     *
     * @param  list<string>  $lines
     */
    private static function quoteStart(array $lines): ?int
    {
        foreach ($lines as $index => $line) {
            $line = trim($line);
            $attribution = preg_match(self::ATTRIBUTION, $line) === 1 || preg_match(self::ADDRESS_END, $line) === 1;
            $separator = $attribution
                || preg_match(self::SEPARATORS[0], $line) === 1
                || preg_match(self::SEPARATORS[1], $line) === 1
                || (preg_match(self::HEADER_FROM, $line) === 1 && self::sentLineFollows($lines, $index));

            if (! $separator || trim(implode('', array_slice($lines, 0, $index))) === '') {
                continue;
            }

            // An attribution that wrapped starts on the line above.
            if ($attribution && $index > 1 && ! self::startsAttribution($line) && self::startsAttribution(trim($lines[$index - 1]))) {
                return $index - 1;
            }

            return $index;
        }

        return null;
    }

    /**
     * @param  list<string>  $lines
     * @return list<string>
     */
    private static function withoutQuotedEnd(array $lines): array
    {
        while ($lines !== []) {
            $last = trim($lines[count($lines) - 1]);

            if ($last === '' || str_starts_with($last, '>')) {
                array_pop($lines);

                continue;
            }

            if (preg_match(self::ATTRIBUTION, $last) === 1 || preg_match(self::ADDRESS_END, $last) === 1) {
                array_pop($lines);

                if ($lines !== [] && ! self::startsAttribution($last) && self::startsAttribution(trim($lines[count($lines) - 1]))) {
                    array_pop($lines);
                }

                continue;
            }

            break;
        }

        return $lines;
    }

    private static function startsAttribution(string $line): bool
    {
        return preg_match(self::ATTRIBUTION_START, $line) === 1;
    }

    /**
     * Whether a Sent: or Date: line follows a From: line: Outlook's header block rather than a sentence.
     *
     * @param  list<string>  $lines
     */
    private static function sentLineFollows(array $lines, int $index): bool
    {
        foreach (array_slice($lines, $index + 1, 4) as $line) {
            if (preg_match(self::HEADER_SENT, trim($line)) === 1) {
                return true;
            }
        }

        return false;
    }
}
