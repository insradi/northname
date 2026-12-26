<?php

namespace App\MailForwarding;

use App\Enums\DomainStatus;
use App\Mail\DeliveryRules;
use App\Models\Domain;
use App\Models\MailAlias;
use App\Models\MailRoute;
use App\ServiceBox\BoxConfiguration;
use App\Settings\Groups\EmailSettings;
use App\Settings\Groups\ForwardingSettings;
use App\Settings\MissingSettingException;
use App\Support\Brand;
use Illuminate\Support\Str;

/**
 * What the service box needs to take and forward email (P62), as part of its configuration (BoxConfiguration): which
 * domains and addresses its Postfix takes mail for and what it answers to the others, which way each address goes, and
 * how forwarded mail leaves. Postfix hands each message to service-box/mail.php, once for every way:
 *
 *   r12@forward.invalid   the way with this id (a MailRoute), or o1@forward.invalid for one of the shop's own addresses
 *   shop@shop.invalid     mail to the shop itself, which comes to the app (App\Mail\Inbound\ShopMail)
 *
 * Neither domain exists, nor can it: `.invalid` is reserved. 15-service-box.sh leads both to mail.php (transport_maps).
 */
final class BoxMail
{
    private const WAYS = 'forward.invalid';

    private const SHOP = 'shop.invalid';

    /** The registry takes domains in any other state out of the DNS. */
    private const LIVE = [DomainStatus::Active, DomainStatus::Expired];

    /** What Postfix answers. 4xx: come back later; 5xx: never. */
    private const OFF = '550 5.2.1 This address is switched off';

    private const PAUSED = '450 4.2.1 This address takes no mail at the moment, try again later';

    private const SUSPENDED = '550 5.2.1 This domain is suspended';

    private const ANSWER = '550 5.1.1 Answers go to the address of whoever wrote the message, not here';

    /** @var array<string, string> */
    private array $domains = [];

    /** @var array<string, string> */
    private array $aliases = [];

    /** @var array<string, string> */
    private array $access = [];

    /** @var list<string> */
    private array $ways = [];

    public function __construct(
        private readonly EmailSettings $email,
        private readonly ForwardingSettings $settings,
        private readonly DeliveryRules $delivery,
    ) {}

    /**
     * @return array<string, string>
     */
    public function files(): array
    {
        [$this->domains, $this->aliases, $this->access, $this->ways] = [[], [], [], []];
        $this->shop();

        $domains = Domain::query()
            ->whereIn('status', array_map(fn (DomainStatus $status): string => $status->value, self::LIVE))
            ->whereHas('mailAliases')
            ->with('mailAliases.routes.destination')
            ->orderBy('name')
            ->get();

        foreach ($domains as $domain) {
            $this->domain($domain);
        }

        return [
            'postfix/domains' => self::table($this->domains),
            'postfix/aliases' => self::table($this->aliases),
            'postfix/access' => self::table($this->access),
            'mail/ways.map' => $this->ways === [] ? '' : implode("\n", $this->ways)."\n",
            'mail/settings.json' => (string) json_encode($this->outgoing(), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            'rspamd/lists-off.map' => implode("\n", SpamLists::off($this->settings->spamLists()))."\n",
        ];
    }

    /**
     * The shop's own domain: the addresses the app reads itself, and those of its people.
     */
    private function shop(): void
    {
        $shop = BoxConfiguration::hostName(Brand::domain());

        if ($shop === null) {
            return;
        }

        $this->domains[$shop] = 'ok';
        $names = [
            ...config()->array('northname.mail_forwarding.shop_addresses'),
            config('northname.mail_forwarding.bounces'),
            Str::before($this->email->fromAddress(), '@'),
            Str::before((string) $this->email->supportAddress(), '@'),
        ];

        foreach ($names as $name) {
            $address = is_string($name) && $name !== '' ? BoxConfiguration::emailAddress($name.'@'.$shop) : null;

            if ($address !== null) {
                $this->aliases[$address] = 'shop@'.self::SHOP;
            }
        }

        $this->access[config()->string('northname.mail_forwarding.sender').'@'.$shop] = self::ANSWER;
        $number = 0;

        foreach ($this->settings->ownAddresses() as $name => $mailboxes) {
            $address = BoxConfiguration::emailAddress($name.'@'.$shop);

            // What the app reads itself stays with it: an answer to a customer must not end in a mailbox elsewhere.
            if ($address === null || isset($this->aliases[$address])) {
                continue;
            }

            $ways = [];

            foreach ($mailboxes as $mailbox) {
                $way = $this->way('o'.(++$number), $address, $mailbox, ForwardFeedback::OWN);

                if ($way !== null) {
                    $ways[] = $way;
                }
            }

            if ($ways !== []) {
                $this->aliases[$address] = implode(', ', $ways);
            }
        }
    }

    private function domain(Domain $domain): void
    {
        $host = BoxConfiguration::hostName($domain->name);

        // The shop's own domain has its addresses in the settings.
        if ($host === null || isset($this->domains[$host])) {
            return;
        }

        $this->domains[$host] = 'ok';

        if ($domain->isSuspended()) {
            $this->access[$host] = self::SUSPENDED;

            return;
        }

        $open = [];

        foreach ($domain->mailAliases as $alias) {
            $address = $alias->isCatchAll() ? '@'.$host : BoxConfiguration::emailAddress($alias->local_part.'@'.$host);

            if ($address === null) {
                continue;
            }

            $ways = $this->ways($alias, $host);

            if ($ways !== []) {
                $this->aliases[$address] = implode(', ', $ways);
                $open[] = $address;

                continue;
            }

            // Postfix looks for the whole address first, then for its domain.
            $this->access[$alias->isCatchAll() ? $host : $address] = $alias->enabled ? self::PAUSED : self::OFF;
        }

        if (isset($this->access[$host])) {
            foreach ($open as $address) {
                $this->access[$address] = 'DUNNO';
            }
        }
    }

    /**
     * The ways an address goes now, as Postfix's recipients; none while it is off, paused or waits for an answer.
     *
     * @return list<string>
     */
    private function ways(MailAlias $alias, string $host): array
    {
        if (! $alias->enabled || $alias->paused_at !== null) {
            return [];
        }

        $ways = [];

        foreach ($alias->routes as $route) {
            $way = $route->destination?->takesMail() === true
                ? $this->way('r'.$route->id, $alias->local_part.'@'.$host, $route->destination->address, $route->token)
                : null;

            if ($way !== null) {
                $ways[] = $way;
            }
        }

        return $ways;
    }

    /**
     * One line of mail/ways.map: the way, the address, the mailbox, the token of its sender's address, and whether this
     * installation may write there at all (staging mostly may not).
     */
    private function way(string $id, string $address, string $mailbox, string $token): ?string
    {
        $to = BoxConfiguration::emailAddress($mailbox);

        if ($to === null || str_starts_with($to, '@')) {
            return null;
        }

        $this->ways[] = implode("\t", [$id, $address, $to, $token, $this->mayWrite($to) ? 'send' : 'hold']);

        return $id.'@'.self::WAYS;
    }

    private function mayWrite(string $address): bool
    {
        // An address this installation receives itself leads to one of its own ways, where the same is asked again.
        return ! $this->delivery->restricted() || $this->delivery->allows([$address], null) || MailRecords::arrivesHere(Str::afterLast($address, '@'));
    }

    /**
     * How forwarded mail leaves: through the connection of Settings → Email, or the one entered for it alone.
     *
     * @return array<string, mixed>
     */
    private function outgoing(): array
    {
        return [
            'relay' => $this->relay(),
            'any_sender' => $this->settings->anySender(),
            'sender' => ForwardFeedback::sender(),
            'bounces' => ForwardFeedback::bounces(),
            'shop' => Brand::name(),
            'host' => MailRecords::host(),
            'limits' => ['domain' => $this->settings->messagesPerDomain(), 'total' => $this->settings->messagesTotal()],
            // Signs the sender's addresses made for bounces, when messages keep their sender (SRS).
            'secret' => hash_hmac('sha256', 'forwarded-senders', config()->string('app.key')),
        ];
    }

    /**
     * @return array{host: string, port: int, encryption: string, username: ?string, password: ?string}|null
     */
    private function relay(): ?array
    {
        $own = BoxConfiguration::hostName((string) $this->settings->relayHost());

        if ($own !== null) {
            return ['host' => $own, 'port' => $this->settings->relayPort(), 'encryption' => $this->settings->relayEncryption(), 'username' => $this->settings->relayUsername(), 'password' => $this->settings->relayPassword()];
        }

        try {
            $host = $this->email->mailer() === 'smtp' ? BoxConfiguration::hostName($this->email->smtpHost()) : null;
        } catch (MissingSettingException) {
            $host = null;
        }

        return $host === null ? null : ['host' => $host, 'port' => $this->email->smtpPort(), 'encryption' => $this->email->smtpEncryption(), 'username' => $this->email->smtpUsername(), 'password' => $this->email->smtpPassword()];
    }

    /**
     * @param  array<string, string>  $entries  Checked for these files already
     */
    private static function table(array $entries): string
    {
        ksort($entries);

        return implode('', array_map(fn (string|int $key, string $value): string => "{$key} {$value}\n", array_keys($entries), $entries));
    }
}
