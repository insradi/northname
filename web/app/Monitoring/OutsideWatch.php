<?php

namespace App\Monitoring;

use App\Models\OutsideWatcher;
use App\ServiceBox\BoxConfiguration;
use App\Settings\Groups\EmailSettings;
use App\Settings\MissingSettingException;
use App\Support\Brand;
use App\Support\Localization\Locales;

/**
 * Looking at the installation from outside (P56): a server that is gone tells nobody. outside/watch.sh does it, on the service
 * box by itself (BoxConfiguration) and on any other machine with the settings staff take from System → Monitoring. What it has
 * to look at and whom it tells is worked out here.
 *
 * The two watch each other. The script asks for the pulse (`/up/monitoring`, App\Monitoring\Pulse) under a name of its own,
 * and the app notes when each of them last did (Checks\SeenFromOutside).
 */
final class OutsideWatch
{
    /** What the service box goes by. */
    public const BOX = 'box';

    public const NAME = '/^[a-z0-9](?:[a-z0-9-]{0,38}[a-z0-9])?$/D';

    public function __construct(private readonly EmailSettings $email) {}

    /**
     * The pulse's address for one of them: signed, so that nobody else can look under its name.
     */
    public static function address(string $name): string
    {
        return self::url('pulse').'?watch='.$name.'.'.self::signature($name);
    }

    /**
     * Whose address this is, from what follows `watch=` in it; null for anything the app hasn't signed.
     */
    public static function who(mixed $watch): ?string
    {
        if (! is_string($watch) || preg_match('/^([a-z0-9-]{1,40})\.([0-9a-f]{32})$/D', $watch, $found) !== 1) {
            return null;
        }

        return hash_equals(self::signature($found[1]), $found[2]) ? $found[1] : null;
    }

    public static function seen(string $name): void
    {
        OutsideWatcher::query()->updateOrCreate(['name' => $name], ['last_seen_at' => now()]);
    }

    /**
     * The settings for the service box, everything filled in; empty while there is nobody to tell or no way to.
     */
    public function forBox(): string
    {
        $mail = $this->mail(withLogin: true);

        return $mail === [] ? '' : $this->lines(self::BOX, ['RESOLVER=127.0.0.1', ...$mail]);
    }

    /**
     * The settings for another machine, for a person to put there. The login of the mail server is left for them to fill in:
     * a machine of its own gets one of its own.
     */
    public function forMachine(string $name): string
    {
        $mail = $this->mail(withLogin: false);
        $blank = fn (string $key): bool => array_filter($mail, fn (string $line): bool => str_starts_with($line, $key.'=')) === [];

        return $this->lines($name, [
            '',
            '# Whom it tells by email, and through which mail server. One that isn\'t the shop\'s tells you also when the shop\'s is down.',
            ...$mail,
            ...array_map(fn (string $key): string => $key.'=', array_values(array_filter(['MAIL_TO', 'MAIL_FROM', 'SMTP'], $blank))),
            'SMTP_USER=',
            'SMTP_PASSWORD=',
            '',
            '# And by push message: an address that takes a text in a POST, such as a topic of your own at ntfy.',
            'PUSH=',
        ]);
    }

    /**
     * Every page it opens, and the status each has to answer with.
     *
     * @return array<string, int>
     */
    public static function pages(string $name): array
    {
        $pages = [];

        foreach (config()->array('northname.monitoring.websites') as $url => $addresses) {
            // Staging is asked at 127.0.0.1, the one address its password doesn't cover: nothing to see from outside.
            if (array_diff((array) $addresses, ['127.0.0.1', '::1']) !== []) {
                $pages[(string) $url] = 200;
            }
        }

        return $pages + [
            // The front page, from the database. On staging nginx asks for the password first.
            self::url('home', ['locale' => Locales::default()]) => app()->environment('production') ? 200 : 401,
            // Payments and bounces are told here. They take a POST and nothing else, so a visitor gets a 405.
            self::url('payments.webhooks.paypal') => 405,
            self::url('payments.webhooks.btcpay') => 405,
            self::url('mail.webhooks.ses') => 405,
            self::address($name) => 200,
        ];
    }

    /**
     * @param  list<string>  $more
     */
    private function lines(string $name, array $more): string
    {
        $lines = [
            '# What outside/watch.sh looks at, and whom it tells (docs/runbooks/monitoring.md). For the machine "'.$name.'".',
            '# Let nobody else read it: the address with "watch=" is this machine\'s own, and there may be a password below.',
            'SHOP='.Brand::name(),
            'WATCHER='.$name,
        ];

        foreach (self::pages($name) as $url => $status) {
            $lines[] = "PAGE={$url} {$status}";
        }

        $lines[] = 'ZONE='.config()->string('northname.monitoring.dns_zone');

        foreach (config()->array('northname.monitoring.nameservers') as $host => $addresses) {
            $addresses = array_filter((array) $addresses, fn (mixed $address): bool => filter_var($address, FILTER_VALIDATE_IP) !== false);

            if ($addresses !== []) {
                $lines[] = "NAMESERVER={$host} ".implode(' ', $addresses);
            }
        }

        // One setting, one line, whatever it contains.
        return implode("\n", array_map(fn (string $line): string => str_replace(["\r", "\n"], ' ', $line), [...$lines, 'DNSSEC=yes', ...$more]))."\n";
    }

    /**
     * How its messages leave: to the addresses of Settings → Email → "Monitoring alerts to", through the shop's mail server.
     *
     * @return list<string> Empty when either is missing
     */
    private function mail(bool $withLogin): array
    {
        $to = array_values(array_filter(array_map(BoxConfiguration::emailAddress(...), $this->email->alertTo())));

        try {
            $host = $this->email->mailer() === 'smtp' ? BoxConfiguration::hostName($this->email->smtpHost()) : null;
        } catch (MissingSettingException) {
            $host = null;
        }

        if ($to === [] || $host === null) {
            return [];
        }

        return [
            ...array_map(fn (string $address): string => 'MAIL_TO='.$address, $to),
            'MAIL_FROM='.$this->email->fromAddress(),
            'SMTP='.($this->email->smtpEncryption() === 'ssl' ? 'smtps' : 'smtp').'://'.$host.':'.$this->email->smtpPort(),
            ...($withLogin && $this->email->smtpUsername() !== null ? ['SMTP_USER='.$this->email->smtpUsername(), 'SMTP_PASSWORD='.$this->email->smtpPassword()] : []),
        ];
    }

    /**
     * @param  array<string, string>  $parameters
     */
    private static function url(string $route, array $parameters = []): string
    {
        // Not the address of the call this is worked out in: the service box asks through its tunnel.
        return rtrim(config()->string('app.url'), '/').route($route, $parameters, false);
    }

    private static function signature(string $name): string
    {
        return substr(hash_hmac('sha256', 'outside-watcher:'.$name, config()->string('app.key')), 0, 32);
    }
}
