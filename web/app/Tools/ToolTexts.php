<?php

namespace App\Tools;

use App\Dns\Records\RecordText;
use App\Enums\HealthSeverity;
use App\Health\Finding;
use App\Health\HealthTexts;
use App\Tools\Dns\NameserverView;

/**
 * What the free tools say about what they found (P70), in the reader's language.
 */
final class ToolTexts
{
    /**
     * A finding of the health check in its own words, except that nobody looks again by themselves.
     *
     * @return array{0: string, 1: string|null}
     */
    public static function finding(Finding $finding, string $domain): array
    {
        [$title, $more] = HealthTexts::text($finding, $domain, false);

        return [$title, $finding->severity === HealthSeverity::Unknown ? __('Try again in a few minutes.') : $more];
    }

    /**
     * How long others may keep an answer. What a resolver has left of it is an odd number of seconds ("20979 seconds"), so that
     * is said roughly.
     */
    public static function remembered(int $seconds): string
    {
        foreach ($seconds % 60 === 0 ? [] : [86400, 3600, 60] as $unit) {
            if ($seconds >= 2 * $unit) {
                return RecordText::ttl((int) round($seconds / $unit) * $unit);
            }
        }

        return RecordText::ttl($seconds);
    }

    /**
     * How one nameserver answered: [words, tone].
     *
     * @return array{0: string, 1: string}
     */
    public static function nameserver(NameserverView $server): array
    {
        return match ($server->state) {
            NameserverView::SAME => [__('Gives this answer'), 'ok'],
            NameserverView::OTHER => [__('Gives another answer'), 'busy'],
            NameserverView::SILENT => [__('Doesn’t answer'), 'bad'],
            NameserverView::REFUSED => [__('Doesn’t have the domain'), 'bad'],
            NameserverView::NOWHERE => [__('Has no address on the internet'), 'bad'],
            default => [__('Not asked: it took too long'), 'muted'],
        };
    }

    /**
     * What each status of a domain at its registry means (RFC 8056 lists them). Those left out say nothing to its owner.
     *
     * @return array<string, string>
     */
    public static function statuses(): array
    {
        $locked = __('Locked: it can’t move to another registrar until it is unlocked.');
        $kept = __('It can’t be deleted.');
        $fixed = __('Its details can’t be changed.');
        $held = __('On hold: taken out of the DNS, so its website and email don’t work.');

        return [
            'active' => __('Nothing out of the ordinary.'),
            'ok' => __('Nothing out of the ordinary.'),
            'client transfer prohibited' => $locked,
            'server transfer prohibited' => $locked,
            'transfer prohibited' => $locked,
            'client delete prohibited' => $kept,
            'server delete prohibited' => $kept,
            'delete prohibited' => $kept,
            'client update prohibited' => $fixed,
            'server update prohibited' => $fixed,
            'update prohibited' => $fixed,
            'client renew prohibited' => __('It can’t be renewed.'),
            'server renew prohibited' => __('It can’t be renewed.'),
            'client hold' => $held,
            'server hold' => $held,
            'inactive' => __('It has no nameservers, so its website and email don’t work.'),
            'add period' => __('Registered in the last few days.'),
            'auto renew period' => __('Renewed by the registry in the last weeks. Its registrar can still take that back.'),
            'renew period' => __('Renewed in the last few days.'),
            'transfer period' => __('Moved to another registrar in the last few days.'),
            'pending transfer' => __('On its way to another registrar.'),
            'redemption period' => __('Expired and switched off. Its holder can still get it back, for more than a renewal costs.'),
            'pending restore' => __('Being restored.'),
            'pending delete' => __('About to be deleted. After that anyone can register it.'),
        ];
    }

    /**
     * What an SPF record says about servers it doesn't list, or null when it leaves that to another record.
     */
    public static function spfRest(string $record): ?string
    {
        if (preg_match('/(?:^|\s)([+?~-]?)all(?:\s|$)/i', $record, $match) !== 1) {
            return preg_match('/(?:^|\s)redirect=/i', $record) === 1 ? null : __('It says nothing about servers it doesn’t list.');
        }

        return match ($match[1]) {
            '-' => __('Messages from any other server are to be refused.'),
            '~' => __('Messages from any other server are suspicious.'),
            '?' => __('It says nothing about servers it doesn’t list.'),
            default => __('Any server in the world may send.'),
        };
    }

    /**
     * What a DMARC record asks receivers to do with a message that fails; null when it doesn't say.
     */
    public static function dmarcPolicy(string $record): ?string
    {
        preg_match('/;\s*p\s*=\s*([a-z]+)\s*(;|$)/i', $record, $match);

        return match (strtolower($match[1] ?? '')) {
            'none' => __('Forgeries are delivered like any message. This only collects reports.'),
            'quarantine' => __('Forgeries go to spam.'),
            'reject' => __('Forgeries are refused.'),
            default => null,
        };
    }

    /**
     * What a DNSSEC algorithm is called (IANA's registry of them).
     */
    public static function algorithm(int $number): string
    {
        $name = match ($number) {
            5 => 'RSA/SHA-1',
            7 => 'RSA/SHA-1 (NSEC3)',
            8 => 'RSA/SHA-256',
            10 => 'RSA/SHA-512',
            13 => 'ECDSA P-256',
            14 => 'ECDSA P-384',
            15 => 'Ed25519',
            16 => 'Ed448',
            default => null,
        };

        return $name === null ? (string) $number : "{$name} ({$number})";
    }
}
