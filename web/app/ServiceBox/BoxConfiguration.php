<?php

namespace App\ServiceBox;

use App\Forwarding\ForwardTarget;
use App\Forwarding\WebHost;
use App\Forwarding\WebHosts;
use App\MailForwarding\BoxMail;
use App\Monitoring\OutsideWatch;
use App\Settings\Groups\EmailSettings;
use App\Settings\MissingSettingException;
use App\Support\Brand;
use App\Support\Localization\Locales;
use Illuminate\Support\Facades\View;
use Illuminate\Support\HtmlString;

/**
 * What the service box runs on (P60): finished files for its nginx and Postfix, the names that need a certificate, and
 * a version that changes with any of them. Everything is worked out here, where it is tested; the agent on the box
 * (service-box/agent.php) only puts the files in place, checks them and says how it went.
 *
 * A name or an address goes into these files only after `hostName()`, `webAddress()`, `label()` or `emailAddress()`:
 * they are configuration, and whatever slipped into them would be an instruction. Their patterns end in `$/D`: without
 * the D a line break at the end would pass.
 */
final class BoxConfiguration
{
    /** A page of the box itself, on its own names. */
    public const KIND_OWN = 'own';

    /** A forwarded name (P61), by the status its visitors get. nginx knows these two (15-service-box.sh). */
    public const KIND_PERMANENT = 'f301';

    public const KIND_TEMPORARY = 'f302';

    /** The first agent that knows what to do with mail (P62). An older one refuses files it has never heard of. */
    public const AGENT_WITH_MAIL = '1.3';

    /** The first one that looks at the shop from outside (P56). */
    public const AGENT_WITH_WATCH = '1.4';

    public function __construct(
        private readonly EmailSettings $email,
        private readonly WebHosts $web,
        private readonly BoxMail $forwards,
        private readonly OutsideWatch $outside,
    ) {}

    /**
     * @param  string  $agent  The version of the agent that asks: a box is updated after the app
     * @return array{version: string, files: array<string, string>, certificates: list<string>, own: list<string>, addresses: list<string>, mail: array{host: string, from: string, shop: string}}
     */
    public function bundle(string $agent = self::AGENT_WITH_WATCH): array
    {
        $own = self::strings(array_filter(array_map(self::hostName(...), array_values(self::ownHosts()))));
        [$kinds, $targets, $names] = $this->hosts($own);

        $bundle = [
            'files' => [
                'nginx/kinds.map' => self::map($kinds),
                'nginx/targets.map' => self::map($targets),
                'nginx/names.map' => self::map($names),
                'nginx/languages.map' => self::lines(['default "'.Locales::default().'";', ...array_map(fn (string $locale): string => "~*^{$locale} \"{$locale}\";", Locales::codes())]),
                'nginx/pages/'.self::KIND_OWN.'.html' => View::make('service-box.own')->render(),
                ...$this->pages(),
                ...(version_compare($agent, self::AGENT_WITH_MAIL, '>=') ? $this->forwards->files() : ['postfix/domains' => '', 'postfix/aliases' => '']),
                ...$this->relay(),
                ...(version_compare($agent, self::AGENT_WITH_WATCH, '>=') ? ['watch/settings' => $this->outside->forBox()] : []),
            ],
            'certificates' => array_map(strval(...), array_keys($kinds)),
            // The box always says how these are doing, and customers' names only when there is a problem.
            'own' => $own,
            'addresses' => self::strings(config()->array('northname.service_box.addresses')),
            'mail' => [
                'host' => self::ownHosts()['mail'],
                'from' => $this->email->fromAddress(),
                'shop' => Brand::name(),
            ],
        ];

        return ['version' => substr(hash('sha256', (string) json_encode($bundle)), 0, 16), ...$bundle];
    }

    /**
     * The names the box itself goes by: where forwarded and parked domains point, and where mail is delivered.
     *
     * @return array{forwarding: string, parking: string, mail: string}
     */
    public static function ownHosts(): array
    {
        return [
            'forwarding' => config()->string('northname.service_box.hosts.forwarding'),
            'parking' => config()->string('northname.service_box.hosts.parking'),
            'mail' => config()->string('northname.service_box.hosts.mail'),
        ];
    }

    /**
     * A host name in the form these files take (ASCII, small letters), or null for anything that isn't one.
     */
    public static function hostName(string $name): ?string
    {
        $name = strtolower(rtrim($name, '.'));

        return strlen($name) <= 253 && preg_match('/^(?:[a-z0-9_](?:[a-z0-9_-]{0,61}[a-z0-9])?\.)+[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])$/D', $name) === 1 ? $name : null;
    }

    /**
     * The address visitors are sent to (ForwardTarget) as a value in nginx's configuration, or null for anything that
     * could mean something else there.
     */
    public static function webAddress(string $target, bool $keepPath): ?string
    {
        return preg_match('~^https?://[a-z0-9][a-z0-9.-]*(?::\d{1,5})?(?:[/?#][A-Za-z0-9._\~!&()*+,;=:@/?#%-]*)?$~D', $target) === 1
            ? ForwardTarget::nginx($target, $keepPath)
            : null;
    }

    /**
     * A domain in its own letters, for the page that shows it; null for anything but letters, digits, hyphens and dots.
     */
    public static function label(string $name): ?string
    {
        return preg_match('/^[\p{L}\p{M}\p{N}.-]{1,253}$/uD', $name) === 1 ? $name : null;
    }

    /**
     * An email address, or "@" and a domain, in the form these files take; null for anything else.
     */
    public static function emailAddress(string $address): ?string
    {
        $address = strtolower(trim($address));
        $at = strrpos($address, '@');

        if ($at === false || self::hostName(substr($address, $at + 1)) === null) {
            return null;
        }

        return preg_match('/^[a-z0-9.!#$%&\'*+\/=?^_`{|}~-]{0,64}$/D', substr($address, 0, $at)) === 1 ? $address : null;
    }

    /**
     * Every name the box answers for on the web: what it shows there, where a forwarded one leads, and the domain a page
     * of ours names. The box's own names are nobody's to forward or park.
     *
     * @param  list<string>  $own
     * @return array{0: array<string, string>, 1: array<string, string>, 2: array<string, string>}
     */
    private function hosts(array $own): array
    {
        $kinds = array_fill_keys($own, self::KIND_OWN);
        $targets = [];
        $names = [];

        foreach ($this->web->all() as $web) {
            $host = self::hostName($web->host);

            if ($host === null || isset($kinds[$host])) {
                continue;
            }

            if ($web->shows !== WebHost::FORWARD) {
                $kinds[$host] = $web->shows;
                $names[$host] = self::label($web->domain) ?? $host;

                continue;
            }

            $target = $web->forward === null ? null : self::webAddress($web->forward->target, $web->forward->keep_path);

            if ($target !== null) {
                $kinds[$host] = $web->forward->permanent ? self::KIND_PERMANENT : self::KIND_TEMPORARY;
                $targets[$host] = $target;
            }
        }

        ksort($kinds);
        ksort($targets);
        ksort($names);

        return [$kinds, $targets, $names];
    }

    /**
     * The pages customers' names show, one for each kind and language. nginx fills in the name (server-side includes).
     *
     * @return array<string, string>
     */
    private function pages(): array
    {
        $pages = [];

        foreach (WebHost::PAGES as $kind) {
            foreach (Locales::codes() as $locale) {
                $pages["nginx/pages/{$kind}-{$locale}.html"] = View::make('service-box.page', [
                    'kind' => $kind,
                    'locale' => $locale,
                    'name' => new HtmlString('<!--#echo var="nn_name" encoding="entity" -->'),
                    'contact' => new HtmlString(str_replace('DOMAIN', '<!--#echo var="host" encoding="entity" -->', rtrim(config()->string('app.url'), '/').route('for-sale', ['locale' => $locale, 'domain' => 'DOMAIN'], false))),
                ])->render();
            }
        }

        return $pages;
    }

    /**
     * @param  array<string, string>  $values  Host name to value, each checked for these files already
     */
    private static function map(array $values): string
    {
        return self::lines(array_map(fn (string|int $host, string $value): string => "{$host} \"{$value}\";", array_keys($values), $values));
    }

    /**
     * How the box's own mail leaves (`northname-box test-mail`; what is forwarded leaves by itself, BoxMail): through the
     * SMTP connection of Settings → Email, and no other way. Until there is one, mail waits on the
     * box. Where the app holds email back (staging), so does the box: only the addresses under "Deliver only to" get any.
     *
     * @return array<string, string>
     */
    private function relay(): array
    {
        try {
            $host = $this->email->mailer() === 'smtp' ? self::hostName($this->email->smtpHost()) : null;
        } catch (MissingSettingException) {
            $host = null;
        }

        if ($host === null) {
            return [
                'postfix/transport' => "* retry:4.3.0 No outgoing mail server is set up yet\n",
                'postfix/relay_password' => '',
            ];
        }

        $server = "[{$host}]:{$this->email->smtpPort()}";
        $service = $this->email->smtpEncryption() === 'ssl' ? 'relay465' : 'smtp';
        $only = self::strings(array_filter(array_map(self::emailAddress(...), $this->email->deliverOnlyTo())));
        $held = $only !== [] || in_array(app()->environment(), config()->array('northname.mail.restricted_environments'), true);
        $user = $this->email->smtpUsername();

        return [
            'postfix/transport' => self::lines($held
                ? [
                    // Postfix looks up the whole address first, then its domain, then "*".
                    ...array_map(fn (string $address): string => ltrim($address, '@')." {$service}:{$server}", $only),
                    '* error:5.7.1 This installation sends only to the addresses its owner allows',
                ]
                : ["* {$service}:{$server}"]),
            'postfix/relay_password' => $user === null ? '' : self::lines(["{$server} {$user}:".$this->email->smtpPassword()]),
        ];
    }

    /**
     * @param  array<int, string>  $lines
     */
    private static function lines(array $lines): string
    {
        // One entry, one line, whatever a setting contains.
        return $lines === [] ? '' : implode("\n", array_map(fn (string $line): string => str_replace(["\r", "\n"], '', $line), $lines))."\n";
    }

    /**
     * @param  array<array-key, mixed>  $values
     * @return list<string>
     */
    private static function strings(array $values): array
    {
        return array_values(array_filter($values, is_string(...)));
    }
}
