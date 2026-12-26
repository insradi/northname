<?php

namespace App\MailForwarding;

/**
 * The public lists the service box's spam filter may ask about a message (P62): the server it comes from and the web
 * addresses in it, never its text. Each belongs to somebody with terms of their own, and a shop is a commercial user, so
 * the operator chooses in Settings → Email forwarding. On from the start are those whose terms allow a small shop to ask
 * for free. The terms were read on 2026-12-23.
 *
 * Rspamd's own feeds (rspamd.com) are for non-commercial use, and never asked: the box doesn't even let the filter
 * reach them (infra/scripts/15-service-box.sh).
 */
final class SpamLists
{
    /** @var array<string, array{label: string, zones: list<string>, default: bool}> */
    private const LISTS = [
        'surbl' => [
            'label' => 'SURBL: web addresses seen in spam. Free for services with fewer than 1,000 users (surbl.org/usage-policy)',
            'zones' => ['multi.surbl.org', 'hashbl.surbl.org'],
            'default' => true,
        ],
        'msbl' => [
            'label' => 'MSBL EBL: mailboxes that spam asks people to write to. Free for small businesses (msbl.org/ebl.html)',
            'zones' => ['ebl.msbl.org'],
            'default' => true,
        ],
        'blocklistde' => [
            'label' => 'blocklist.de: servers caught attacking others. Its terms set no limit for lookups (blocklist.de)',
            'zones' => ['bl.blocklist.de'],
            'default' => true,
        ],
        'spamhaus' => [
            'label' => 'Spamhaus (ZEN and DBL): the best known list. A commercial filter needs a subscription (spamhaus.org)',
            'zones' => ['zen.spamhaus.org', 'dbl.spamhaus.org'],
            'default' => false,
        ],
        'uribl' => [
            'label' => 'URIBL: web addresses seen in spam. Free for non-commercial use only (uribl.com)',
            'zones' => ['multi.uribl.com'],
            'default' => false,
        ],
        'dnswl' => [
            'label' => 'DNSWL: servers known to behave, against mistakes. Free up to 100,000 lookups a day, but not for sellers of filters (dnswl.org)',
            'zones' => ['list.dnswl.org', 'dwl.dnswl.org'],
            'default' => false,
        ],
        'mailspike' => [
            'label' => 'Mailspike: the reputation of servers. Read its terms first (mailspike.io)',
            'zones' => ['rep.mailspike.net'],
            'default' => false,
        ],
        'sem' => [
            'label' => 'Spam Eating Monkey: servers, and domains registered days ago. Read its terms first (spameatingmonkey.com)',
            'zones' => ['bl.spameatingmonkey.net', 'bl.ipv6.spameatingmonkey.net', 'uribl.spameatingmonkey.net', 'fresh15.spameatingmonkey.net'],
            'default' => false,
        ],
        'senderscore' => [
            'label' => 'Sender Score: the reputation of servers. Read its terms first (validity.com)',
            'zones' => ['score.senderscore.com', 'bl.score.senderscore.com'],
            'default' => false,
        ],
        'virusfree' => [
            'label' => 'virusfree.cz: the reputation of servers. Read its terms first (virusfree.cz)',
            'zones' => ['bip.virusfree.cz'],
            'default' => false,
        ],
    ];

    private const NEVER = ['email.rspamd.com', 'uribl.rspamd.com'];

    /**
     * For the settings page: key => what it is and what its terms say.
     *
     * @return array<string, string>
     */
    public static function options(): array
    {
        return array_map(fn (array $list): string => $list['label'], self::LISTS);
    }

    public static function default(): string
    {
        return implode(',', array_keys(array_filter(self::LISTS, fn (array $list): bool => $list['default'])));
    }

    /**
     * The names the filter must not ask, when only $chosen may be.
     *
     * @param  list<string>  $chosen
     * @return list<string>
     */
    public static function off(array $chosen): array
    {
        $off = self::NEVER;

        foreach (self::LISTS as $key => $list) {
            if (! in_array($key, $chosen, true)) {
                array_push($off, ...$list['zones']);
            }
        }

        sort($off);

        return $off;
    }
}
