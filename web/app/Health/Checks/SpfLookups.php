<?php

namespace App\Health\Checks;

use App\Dns\Records\RecordText;
use App\Health\Dns\DnsAnswer;
use App\Health\HealthContext;

/**
 * How many questions to the DNS an SPF record costs whoever checks a message against it (P70, RFC 7208 section 4.6.4). Ten
 * are allowed, those of the records it includes among them, and with one more the whole record counts as broken. So it does
 * when it includes a domain that has no SPF record.
 */
final readonly class SpfLookups
{
    public const MOST = 10;

    /** Far enough past the limit: nobody needs to know by how much. */
    private const STOP = 20;

    /**
     * @param  list<string>  $missing  Domains it includes that have no SPF record
     */
    public function __construct(public int $count, public array $missing) {}

    /**
     * Null when an answer didn't come, so that nobody can tell.
     */
    public static function of(string $record, HealthContext $context): ?self
    {
        $count = 0;
        $missing = [];
        $seen = [];
        $records = [$record];

        while ($records !== [] && $count <= self::STOP) {
            $terms = preg_split('/\s+/', mb_strtolower(trim(array_shift($records)))) ?: [];
            $ends = array_any($terms, fn (string $term): bool => preg_match('/^[+?~-]?all$/', $term) === 1);

            foreach ($terms as $term) {
                $other = null;

                if (preg_match('/^[+?~-]?include:(\S+)$/', $term, $match) === 1 || (! $ends && preg_match('/^redirect=(\S+)$/', $term, $match) === 1)) {
                    $other = rtrim($match[1], '.');
                } elseif (preg_match('#^[+?~-]?(a|mx|ptr|exists)([:/].*)?$#', $term) !== 1) {
                    continue;
                }

                $count++;

                // What a macro (%{i}) stands for depends on the message.
                if ($other === null || str_contains($other, '%') || isset($seen[$other])) {
                    continue;
                }

                if (! $context->hasTime()) {
                    return null;
                }

                $seen[$other] = true;
                $answer = $context->dns->resolve($other, 'TXT');

                if (! $answer->reached() || $answer->status === DnsAnswer::SERVFAIL) {
                    return null;
                }

                $included = self::records($answer);
                $included === [] ? $missing[] = $other : $records[] = $included[0];
            }
        }

        return new self($count, $missing);
    }

    /**
     * The SPF records among the TXT records of an answer.
     *
     * @return list<string>
     */
    public static function records(DnsAnswer $answer): array
    {
        $texts = array_map(fn (string $data): string => trim(RecordText::decodeTxt($data)), $answer->data('TXT'));

        return array_values(array_filter($texts, fn (string $text): bool => preg_match('/^v=spf1(\s|$)/i', $text) === 1));
    }
}
