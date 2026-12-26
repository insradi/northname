<?php

namespace App\Health\Checks;

use App\Dns\Records\RecordText;
use App\Dns\Records\SpfRecord;
use App\Enums\HealthSeverity;
use App\Health\Dns\DnsAnswer;
use App\Health\Finding;
use App\Health\HealthContext;
use App\Health\MailRecordsSeen;
use App\MailForwarding\EmailForwards;
use App\MailForwarding\MailRecords;

/**
 * Are the email records right for how the domain is used (P64)? With mail servers, SPF and DMARC should be there and
 * well formed, and every mail server should resolve. A domain that says it takes no email (null MX) should also say
 * that nobody sends in its name (SPF -all, DMARC); one with no mail servers at all is told how to say so. Where we
 * forward a domain's email (P62), its addresses and its MX record have to agree.
 */
final class MailCheck implements HealthCheck
{
    public function run(HealthContext $context): array
    {
        if ($context->delegated !== true) {
            return [];
        }

        if (! $context->hasTime()) {
            return [Finding::of('mail.unknown', HealthSeverity::Unknown)];
        }

        $mxAnswer = $context->dns->resolve($context->name, 'MX');

        if (! $mxAnswer->reached() || $mxAnswer->status === DnsAnswer::SERVFAIL) {
            return [Finding::of('mail.unknown', HealthSeverity::Unknown)];
        }

        $servers = [];

        foreach ($mxAnswer->data('MX', $context->name) as $mx) {
            $parts = preg_split('/\s+/', trim($mx)) ?: [];

            if (count($parts) === 2) {
                $servers[] = strtolower(rtrim($parts[1], '.'));
            }
        }

        $ours = $context->domain !== null && EmailForwards::offered() ? MailRecords::host() : null;
        $here = $ours !== null && in_array($ours, $servers, true);
        $addresses = $ours !== null && $context->domain->mailAliases()->exists();

        // Addresses to forward (P62), and no email that comes to them.
        if ($addresses && ! $here) {
            return [Finding::of('mail.not_forwarded', HealthSeverity::Warn)];
        }

        $spf = array_values(array_filter(self::texts($context->dns->resolve($context->name, 'TXT'), $context->name), fn (string $text): bool => preg_match('/^v=spf1(\s|$)/i', $text) === 1));
        $dmarc = array_values(array_filter(self::texts($context->dns->resolve('_dmarc.'.$context->name, 'TXT'), '_dmarc.'.$context->name), fn (string $text): bool => preg_match('/^v=DMARC1(\s*;|\s*$)/i', $text) === 1));
        $context->mail = new MailRecordsSeen($mxAnswer->data('MX', $context->name), $spf, $dmarc);

        if ($servers === []) {
            return [Finding::of('mail.none', HealthSeverity::Info)];
        }

        // "0 ." (RFC 7505): the domain takes no email.
        if ($servers === ['']) {
            $complete = count($spf) === 1 && preg_match('/(^|\s)-all(\s|$)/i', $spf[0]) === 1 && count($dmarc) === 1;

            return [Finding::of($complete ? 'mail.no_email' : 'mail.no_email_incomplete', $complete ? HealthSeverity::Ok : HealthSeverity::Info)];
        }

        $findings = $here && ! $addresses ? [Finding::of('mail.forward_empty', HealthSeverity::Warn)] : [];

        foreach (array_unique(array_filter($servers)) as $server) {
            if (! $context->hasTime()) {
                break;
            }

            if ($context->addresses($server) === []) {
                $findings[] = Finding::of('mail.mx_unresolvable', HealthSeverity::Bad, ['host' => $server]);
            }
        }

        array_push($findings, ...self::spf($spf, $context), ...self::dmarc($dmarc));

        return match (true) {
            $findings !== [] => $findings,
            $here => [Finding::of('mail.forwarded', HealthSeverity::Ok)],
            default => [Finding::of('mail.ok', HealthSeverity::Ok, ['servers' => array_values(array_unique($servers))])],
        };
    }

    /**
     * @param  list<string>  $records
     * @return list<Finding>
     */
    private static function spf(array $records, HealthContext $context): array
    {
        if ($records === []) {
            return [Finding::of('mail.spf_missing', HealthSeverity::Warn)];
        }

        if (count($records) > 1) {
            return [Finding::of('mail.spf_multiple', HealthSeverity::Bad, ['count' => count($records)])];
        }

        foreach (preg_split('/\s+/', trim($records[0])) ?: [] as $index => $term) {
            if ($index === 0 || $term === '') {
                continue;
            }

            if (preg_match('/^\+?all$/i', $term) === 1) {
                return [Finding::of('mail.spf_allows_all', HealthSeverity::Bad)];
            }

            $valid = preg_match('/^[?~-]all$/i', $term) === 1
                || SpfRecord::isMechanism($term)
                || preg_match('/^[a-z][a-z0-9_.-]*=\S+$/i', $term) === 1;

            if (! $valid) {
                return [Finding::of('mail.spf_invalid', HealthSeverity::Warn, ['term' => mb_substr($term, 0, 80)])];
            }
        }

        $lookups = SpfLookups::of($records[0], $context);

        return array_values(array_filter([
            $lookups === null || $lookups->missing === [] ? null : Finding::of('mail.spf_include_missing', HealthSeverity::Bad, ['host' => $lookups->missing[0]]),
            $lookups === null || $lookups->count <= SpfLookups::MOST ? null : Finding::of('mail.spf_lookups', HealthSeverity::Bad, ['count' => $lookups->count]),
        ]));
    }

    /**
     * @param  list<string>  $records
     * @return list<Finding>
     */
    private static function dmarc(array $records): array
    {
        if ($records === []) {
            return [Finding::of('mail.dmarc_missing', HealthSeverity::Warn)];
        }

        if (count($records) > 1) {
            return [Finding::of('mail.dmarc_multiple', HealthSeverity::Bad, ['count' => count($records)])];
        }

        return preg_match('/;\s*p\s*=\s*(none|quarantine|reject)\s*(;|$)/i', $records[0]) === 1
            ? []
            : [Finding::of('mail.dmarc_invalid', HealthSeverity::Warn)];
    }

    /**
     * The texts of the TXT records at $name, their strings joined and unquoted.
     *
     * @return list<string>
     */
    private static function texts(DnsAnswer $answer, string $name): array
    {
        return array_map(fn (string $data): string => trim(RecordText::decodeTxt($data)), $answer->data('TXT', $name));
    }
}
