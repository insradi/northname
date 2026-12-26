<?php

namespace App\Health\Dns;

use App\Enums\DnssecValidation;
use Illuminate\Support\Facades\Process;

/**
 * DNS through BIND's own tools on the server (P64): dig for the questions, delv for DNSSEC validation, which delv does
 * itself from the root's key rather than trusting a resolver. Names, servers and types are checked before they reach
 * a command line, so nothing a customer typed can become an option.
 *
 * The name goes after `-q` and the type after `-t`. Without them both programs take some endings for words of their own:
 * `dig in DS` asks about the root in the class IN, and `dig mx DS` for MX records (P70).
 */
class DigLookup implements DnsLookup
{
    /** The record types that may be asked about: those of the health check, and the rest of what the DNS lookup offers (P70). */
    public const TYPES = ['A', 'AAAA', 'NS', 'SOA', 'DS', 'DNSKEY', 'MX', 'TXT', 'CNAME', 'CAA', 'SRV', 'TLSA', 'HTTPS', 'PTR'];

    public function ask(string $server, string $name, string $type): DnsAnswer
    {
        if (! self::isServer($server) || ! self::isName($name) || ! in_array($type, self::TYPES, true)) {
            return new DnsAnswer(DnsAnswer::ERROR);
        }

        return $this->dig(['+norec', '+time=2', '+tries=2', '@'.$server, '-q', $name, '-t', $type]);
    }

    public function resolve(string $name, string $type): DnsAnswer
    {
        if (! self::isName($name) || ! in_array($type, self::TYPES, true)) {
            return new DnsAnswer(DnsAnswer::ERROR);
        }

        return $this->dig(['+cd', '+time=2', '+tries=2', '-q', $name, '-t', $type]);
    }

    public function validation(string $name, string $type): DnssecValidation
    {
        if (! self::isName($name) || ! in_array($type, self::TYPES, true)) {
            return DnssecValidation::Unknown;
        }

        $result = Process::timeout(20)->run(['delv', '+nodnssec', '-q', $name, '-t', $type]);
        $validation = self::validationOf($result->output()."\n".$result->errorOutput());

        if ($validation !== null) {
            return $validation;
        }

        // delv failed. If the same question resolves with validation switched off, the signatures are what fail.
        $insecure = Process::timeout(20)->run(['delv', '-i', '+nodnssec', '-q', $name, '-t', $type]);

        return self::resolvesWithoutValidation($insecure->output()."\n".$insecure->errorOutput())
            ? DnssecValidation::Bogus
            : DnssecValidation::Unknown;
    }

    /**
     * dig's answer (with +noall +comments +answer +authority +additional) as an answer; TIMEOUT when no server
     * replied (exit code 9), ERROR when dig printed no header at all.
     */
    public static function parse(string $output, int $exitCode): DnsAnswer
    {
        if (preg_match('/^;; ->>HEADER<<- .*status: ([A-Z]+)/m', $output, $header) !== 1) {
            return new DnsAnswer($exitCode === 9 || str_contains($output, 'timed out') ? DnsAnswer::TIMEOUT : DnsAnswer::ERROR);
        }

        $flags = preg_match('/^;; flags:([a-z ]*);/m', $output, $flagLine) === 1 ? preg_split('/\s+/', trim($flagLine[1])) : [];
        /** @var array{answer: list<DnsRecordLine>, authority: list<DnsRecordLine>, additional: list<DnsRecordLine>} $sections */
        $sections = ['answer' => [], 'authority' => [], 'additional' => []];
        $current = null;

        foreach (preg_split('/\R/', $output) ?: [] as $line) {
            if (preg_match('/^;; (ANSWER|AUTHORITY|ADDITIONAL) SECTION:/', $line, $section) === 1) {
                $current = match ($section[1]) {
                    'ANSWER' => 'answer',
                    'AUTHORITY' => 'authority',
                    default => 'additional',
                };

                continue;
            }

            if ($current === null || $line === '' || str_starts_with($line, ';')) {
                continue;
            }

            $parts = preg_split('/\s+/', trim($line), 5) ?: [];

            if (count($parts) === 5 && ctype_digit($parts[1])) {
                $sections[$current][] = new DnsRecordLine(strtolower(rtrim($parts[0], '.')), strtoupper($parts[3]), (int) $parts[1], trim($parts[4]));
            }
        }

        return new DnsAnswer($header[1], in_array('aa', $flags ?: [], true), $sections['answer'], $sections['authority'], $sections['additional']);
    }

    /**
     * What delv's first comment says; null when it failed and did not say why in terms of validation.
     */
    public static function validationOf(string $output): ?DnssecValidation
    {
        return match (true) {
            str_contains($output, 'fully validated') => DnssecValidation::Secure,
            str_contains($output, 'unsigned answer') => DnssecValidation::Insecure,
            // A negative answer that didn't come with a validation line, or no answer at all: nothing to go on.
            preg_match('/resolution failed: (ncache|timed out)/', $output) === 1 => DnssecValidation::Unknown,
            str_contains($output, 'resolution failed') => null,
            default => DnssecValidation::Unknown,
        };
    }

    /**
     * Whether delv -i (validation off) got an answer, positive or negative.
     */
    public static function resolvesWithoutValidation(string $output): bool
    {
        return str_contains($output, 'answer not validated')
            || str_contains($output, 'unsigned answer')
            || str_contains($output, 'negative response')
            || preg_match('/^[^;\s]\S*\s+\d+\s+IN\s+/m', $output) === 1;
    }

    /**
     * @param  list<string>  $arguments
     */
    private function dig(array $arguments): DnsAnswer
    {
        $result = Process::timeout(15)->run(['dig', '+noall', '+comments', '+answer', '+authority', '+additional', ...$arguments]);

        return self::parse($result->output(), $result->exitCode() ?? 1);
    }

    private static function isName(string $name): bool
    {
        return strlen($name) <= 253 && preg_match('/^[a-z0-9_](?:[a-z0-9_.-]*[a-z0-9_])?\.?$/iD', $name) === 1;
    }

    private static function isServer(string $server): bool
    {
        return filter_var($server, FILTER_VALIDATE_IP) !== false || self::isName($server);
    }
}
