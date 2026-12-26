<?php

/*
 * What the service box does with each message it takes (P62). Postfix starts this once for every way a message goes
 * (master.cf, written by infra/scripts/15-service-box.sh), with the message on standard input:
 *
 *   mail.php forward <sender> <way> <recipient>   sends it on to a mailbox elsewhere
 *   mail.php shop <sender> <recipient>            hands mail to the shop itself to the app
 *
 * A bounce has no sender, which Postfix writes as "<>" here.
 *
 * It ends with 0 when the message is dealt with, and with 75 when Postfix should come back with it later: Postfix keeps the
 * message until then, so nothing is lost while the outgoing mail server or the app is away. Afterwards nothing of it is left
 * here but a line for the app: which address, the sender's domain, when, and what happened.
 *
 * A mail provider such as Amazon SES takes mail only from addresses the shop has verified. So a forwarded message leaves in
 * the shop's name, as "Anna via (shop)", and answers go to Anna. A mail server that takes any sender gets the message as it
 * came; only the envelope's sender becomes ours, which keeps SPF right and brings bounces back here (Returning).
 *
 * Which ways there are and how mail leaves is in the box's configuration (App\MailForwarding\BoxMail). Like the agent, this
 * is one file without dependencies, tested by the app (tests/Feature/MailForwarding).
 */

namespace Northname\ServiceBox;

use RuntimeException;
use Throwable;

require_once __DIR__.'/agent.php';

/** Not now: Postfix comes back with the message. */
final class NotNow extends RuntimeException {}

/** Never: coming back wouldn't help. */
final class Refused extends RuntimeException {}

/**
 * How mail leaves, from the configuration.
 */
final readonly class Outgoing
{
    /**
     * @param  array{host: string, port: int, encryption: string, username: ?string, password: ?string}|null  $relay
     */
    public function __construct(
        public ?array $relay,
        public bool $anySender,
        /** What people see, and where bounces come back. */
        public string $sender,
        public string $bounces,
        public string $shop,
        public string $host,
        public int $perDomain,
        public int $total,
        public string $secret,
    ) {}

    public static function read(string $folder): self
    {
        $data = json_decode((string) @file_get_contents($folder.'/live/mail/settings.json'), true);

        if (! is_array($data) || ! is_string($data['sender'] ?? null) || ! is_string($data['bounces'] ?? null)) {
            throw new NotNow('This box has no configuration for mail yet.');
        }

        $relay = is_array($data['relay'] ?? null) ? $data['relay'] : null;

        return new self(
            $relay === null ? null : [
                'host' => (string) $relay['host'],
                'port' => (int) $relay['port'],
                'encryption' => (string) $relay['encryption'],
                'username' => isset($relay['username']) ? (string) $relay['username'] : null,
                'password' => isset($relay['password']) ? (string) $relay['password'] : null,
            ],
            ($data['any_sender'] ?? false) === true,
            $data['sender'],
            $data['bounces'],
            (string) ($data['shop'] ?? ''),
            (string) ($data['host'] ?? ''),
            (int) ($data['limits']['domain'] ?? 0),
            (int) ($data['limits']['total'] ?? 0),
            (string) ($data['secret'] ?? ''),
        );
    }
}

/**
 * One way a message goes: from an address to one mailbox.
 */
final readonly class Way
{
    public function __construct(
        public string $id,
        public string $address,
        public string $mailbox,
        public string $token,
        public bool $send,
    ) {}

    public static function find(string $folder, string $id): ?self
    {
        $file = @fopen($folder.'/live/mail/ways.map', 'r');

        if ($file === false) {
            throw new NotNow('This box has no configuration for mail yet.');
        }

        try {
            while (($line = fgets($file)) !== false) {
                $parts = explode("\t", rtrim($line, "\n"));

                if ($parts[0] === $id && count($parts) === 5) {
                    return new self($parts[0], $parts[1], $parts[2], $parts[3], $parts[4] === 'send');
                }
            }
        } finally {
            fclose($file);
        }

        return null;
    }
}

/**
 * Email addresses with their names, as they stand in a header.
 */
final class Addresses
{
    /**
     * Those that really are addresses; what isn't is left out rather than passed on, because the next mail server would
     * refuse the whole message for it.
     *
     * @return list<array{name: string, address: string}>
     */
    public static function read(string $value): array
    {
        $found = [];

        foreach (self::pieces($value) as $piece) {
            // A group: "friends: anna@example.org, ben@example.org;"
            $piece = trim((string) preg_replace('/^[^"<@(]*:/', '', $piece), " \t;");

            if (preg_match('/^(.*)<([^<>]*)>[^<>]*$/s', $piece, $parts) === 1) {
                [$name, $address] = [$parts[1], $parts[2]];
            } else {
                $name = preg_match('/\(([^()]*)\)/', $piece, $comment) === 1 ? $comment[1] : '';
                $address = (string) preg_replace('/\([^()]*\)/', '', $piece);
            }

            $address = trim($address);

            if (filter_var($address, FILTER_VALIDATE_EMAIL) !== false) {
                $found[] = ['name' => self::name($name), 'address' => $address];
            }
        }

        return $found;
    }

    /**
     * @param  list<array{name: string, address: string}>  $addresses
     */
    public static function write(array $addresses): string
    {
        return implode(",\n ", array_map(fn (array $one): string => $one['name'] === '' ? $one['address'] : self::phrase($one['name']).' <'.$one['address'].'>', $addresses));
    }

    /**
     * Text for a header that may hold letters of any alphabet (RFC 2047).
     */
    public static function encoded(string $text): string
    {
        if (preg_match('/^[\x20-\x7E]*$/D', $text) === 1) {
            return $text;
        }

        $words = [];
        $word = '';

        foreach (preg_split('//u', self::utf8($text), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $letter) {
            // 45 bytes make 60 characters, which leaves room for the marks around them.
            if (strlen($word.$letter) > 45) {
                $words[] = $word;
                $word = '';
            }

            $word .= $letter;
        }

        return implode("\n ", array_map(fn (string $word): string => '=?UTF-8?B?'.base64_encode($word).'?=', [...$words, $word]));
    }

    /**
     * Text as UTF-8. Raw letters in a header are against the rules, so nobody says which alphabet they are in: what
     * isn't UTF-8 is taken for the old Western one.
     */
    public static function utf8(string $text): string
    {
        return preg_match('//u', $text) === 1 ? $text : (string) @iconv('ISO-8859-1', 'UTF-8', $text);
    }

    /**
     * Split at the commas between addresses, not at those in a name.
     *
     * @return list<string>
     */
    private static function pieces(string $value): array
    {
        $pieces = [''];
        $quoted = false;
        $inside = 0;

        for ($at = 0, $end = strlen($value); $at < $end; $at++) {
            $sign = $value[$at];

            if ($quoted) {
                if ($sign === '\\' && $at + 1 < $end) {
                    $sign .= $value[++$at];
                } elseif ($sign === '"') {
                    $quoted = false;
                }
            } elseif ($sign === '"') {
                $quoted = true;
            } elseif ($sign === '<' || $sign === '(') {
                $inside++;
            } elseif ($sign === '>' || $sign === ')') {
                $inside = max(0, $inside - 1);
            } elseif ($sign === ',' && $inside === 0) {
                $pieces[] = '';

                continue;
            }

            $pieces[count($pieces) - 1] .= $sign;
        }

        return $pieces;
    }

    /**
     * A name as people read it: without its quotes, encoded words decoded, in one line.
     */
    private static function name(string $name): string
    {
        $name = trim($name);

        if (preg_match('/^"(.*)"$/s', $name, $inside) === 1) {
            $name = (string) preg_replace('/\\\\(.)/s', '$1', $inside[1]);
        }

        $decoded = str_contains($name, '=?') ? @iconv_mime_decode($name, ICONV_MIME_DECODE_CONTINUE_ON_ERROR, 'UTF-8') : $name;
        $name = self::utf8($decoded === false ? '' : $decoded);
        $name = trim((string) preg_replace('/[\s\p{C}]+/u', ' ', $name));

        return preg_match('/^.{1,120}/u', $name, $start) === 1 ? $start[0] : '';
    }

    private static function phrase(string $name): string
    {
        return preg_match('/^[\x20-\x7E]*$/D', $name) === 1 ? '"'.addcslashes($name, '"\\').'"' : self::encoded($name);
    }
}

/**
 * A message as it came: its header, to read and change, and its body, which is only ever copied.
 */
final class Message
{
    private const LONGEST_HEADER = 512 * 1024;

    /** A line of an email has at most 998 characters (RFC 5322). */
    private const LONGEST_LINE = 900;

    /**
     * @param  list<array{0: string, 1: string}>  $fields  Name and value of each, folded as they came
     * @param  resource  $body
     */
    private function __construct(private array $fields, private $body, private string $first = '') {}

    /**
     * @param  resource  $stream
     */
    public static function read($stream): self
    {
        $fields = [];
        $size = 0;
        $first = '';

        while (($line = fgets($stream)) !== false) {
            $size += strlen($line);

            if ($size > self::LONGEST_HEADER) {
                throw new Refused('The header of the message is too long.');
            }

            $text = rtrim($line, "\r\n");

            if ($text === '') {
                break;
            }

            if ($fields !== [] && ($text[0] === ' ' || $text[0] === "\t")) {
                $fields[count($fields) - 1][1] .= "\n".$text;
            } elseif (preg_match('/^([!-9;-~]+)[ \t]*:(.*)$/s', $text, $parts) === 1) {
                $fields[] = [$parts[1], $parts[2]];
            } else {
                // No header any more, and no empty line before it either: the body has begun.
                $first = $text."\n";

                break;
            }
        }

        return new self($fields, $stream, $first);
    }

    /**
     * The same header with another body, for a message that goes two ways.
     *
     * @param  resource  $body
     */
    public function withBody($body): self
    {
        return new self($this->fields, $body, $this->first);
    }

    /**
     * Every value of a field, each in one line.
     *
     * @return list<string>
     */
    public function values(string $name): array
    {
        $values = [];

        foreach ($this->fields as [$is, $value]) {
            if (strcasecmp($is, $name) === 0) {
                $values[] = trim((string) preg_replace('/\s*\n\s+/', ' ', $value));
            }
        }

        return $values;
    }

    public function value(string $name): ?string
    {
        return $this->values($name)[0] ?? null;
    }

    /**
     * Takes fields out, all of each name; a name that ends in * stands for all that begin like it.
     */
    public function without(string ...$names): void
    {
        $gone = fn (string $is): bool => array_any($names, fn (string $name): bool => str_ends_with($name, '*')
            ? strncasecmp($is, $name, strlen($name) - 1) === 0
            : strcasecmp($is, $name) === 0);
        $this->fields = array_values(array_filter($this->fields, fn (array $field): bool => ! $gone($field[0])));
    }

    public function set(string $name, string $value): void
    {
        $this->without($name);
        $this->add($name, $value);
    }

    public function add(string $name, string $value): void
    {
        $this->fields[] = [$name, ' '.$value];
    }

    /**
     * Keeps only the first of fields that may be there once.
     *
     * @param  list<string>  $names
     */
    public function once(array $names): void
    {
        $once = array_fill_keys(array_map(strtolower(...), $names), false);
        $fields = [];

        foreach ($this->fields as $field) {
            $name = strtolower($field[0]);

            if (isset($once[$name]) && $once[$name]) {
                continue;
            }

            if (isset($once[$name])) {
                $once[$name] = true;
            }

            $fields[] = $field;
        }

        $this->fields = $fields;
    }

    /**
     * Raw letters of other alphabets become encoded words, or a question mark in a field that can't have those.
     */
    public function toAscii(): void
    {
        foreach ($this->fields as $index => [$name, $value]) {
            if (preg_match('/[^\t\n\x20-\x7E]/', $value) === 1) {
                $this->fields[$index][1] = preg_match('/^(Subject|Comments|Keywords|Organization|Thread-Topic|X-.*)$/i', $name) === 1
                    ? ' '.Addresses::encoded(trim((string) preg_replace('/\s+/', ' ', Addresses::utf8($value))))
                    : (string) preg_replace('/[^\t\n\x20-\x7E]/', '?', $value);
            }
        }
    }

    /**
     * The header as it is sent, with the line ends of SMTP, and the empty line after it.
     */
    public function header(): string
    {
        $lines = '';

        foreach ($this->fields as [$name, $value]) {
            $lines .= $name.':'.str_replace("\n", "\r\n", self::folded($value))."\r\n";
        }

        return $lines."\r\n";
    }

    /**
     * The body, piece by piece, in lines that end as SMTP wants them. A line longer than allowed is broken, as mail servers
     * do.
     *
     * @return iterable<string>
     */
    public function body(): iterable
    {
        if ($this->first !== '') {
            yield rtrim($this->first, "\n")."\r\n";
        }

        $cut = false;

        while (($piece = fgets($this->body, 990)) !== false) {
            // The end of a line that was cut exactly there.
            if (! $cut || rtrim($piece, "\r\n") !== '') {
                yield rtrim($piece, "\r\n")."\r\n";
            }

            $cut = ! str_ends_with($piece, "\n");
        }
    }

    /**
     * Header and text for the app, which reads no attachments: what is in them is left out here already.
     */
    public function brief(int $most): string
    {
        $brief = $this->header();
        $inPartHeader = true;
        $partHeader = '';
        $skip = false;

        foreach ($this->body() as $line) {
            $text = rtrim($line, "\r\n");

            if (str_starts_with($text, '--')) {
                [$inPartHeader, $partHeader, $skip] = [true, '', false];
            } elseif ($inPartHeader) {
                $partHeader .= $text."\n";

                if ($text === '') {
                    $inPartHeader = false;
                    $skip = preg_match('/^content-transfer-encoding:\s*base64/im', $partHeader) === 1 && preg_match('~^content-type:\s*text/~im', $partHeader) !== 1;
                }
            } elseif ($skip) {
                continue;
            }

            if (strlen($brief) + strlen($line) > $most) {
                break;
            }

            $brief .= $line;
        }

        return $brief;
    }

    private static function folded(string $value): string
    {
        if (array_all(explode("\n", $value), fn (string $line): bool => strlen($line) <= self::LONGEST_LINE)) {
            return $value;
        }

        return ' '.wordwrap(trim((string) preg_replace('/\s*\n\s+/', ' ', $value)), self::LONGEST_LINE, "\n ", true);
    }
}

/**
 * What the spam filter (Rspamd) found, from the fields it put in. It takes out what others wrote under these names.
 */
final readonly class Verdict
{
    public function __construct(
        /** Probably spam, though not clear enough to refuse. */
        public bool $spam,
        public string $score,
        /** The sender's address is really theirs: DMARC says so, or SPF or DKIM for the very domain. */
        public bool $authentic,
        public string $results,
    ) {}

    public static function of(Message $message, string $host): self
    {
        $status = (string) $message->value('X-Spam-Status');
        $results = '';

        foreach ($message->values('Authentication-Results') as $value) {
            if (stripos($value, $host.';') === 0) {
                $results = $value;

                break;
            }
        }

        $from = strtolower(substr((string) strrchr(Addresses::read((string) $message->value('From'))[0]['address'] ?? '', '@'), 1));
        $same = fn (string $domain): bool => $domain !== '' && ($domain === $from || str_ends_with($from, '.'.$domain) || str_ends_with($domain, '.'.$from));
        $signed = preg_match_all('/\bdkim=pass\b[^;]*\bheader\.d=([a-z0-9.-]+)/i', $results, $signers) > 0 && array_any($signers[1], fn (string $domain): bool => $same(strtolower($domain)));
        $sent = preg_match('/\bspf=pass\b[^;]*\bsmtp\.mailfrom="?(?:[^@;\s"]*@)?([a-z0-9.-]+)/i', $results, $server) === 1 && $same(strtolower($server[1]));

        return new self(
            preg_match('/^yes\b/i', $status) === 1,
            preg_match('/score=(-?[0-9.]+)/i', $status, $score) === 1 ? $score[1] : '',
            // Where the domain has a rule of its own (DMARC), its word counts.
            preg_match('/\bdmarc=(pass|fail|none)\b/i', $results, $dmarc) === 1 && strtolower($dmarc[1]) !== 'none' ? strtolower($dmarc[1]) === 'pass' : $signed || $sent,
            $results,
        );
    }
}

/**
 * The envelope's sender of a message that keeps the one in its header: an address of ours with the real one in it, signed,
 * so that a bounce finds its way back and nobody can have us send mail to whom they like (as SRS does).
 */
final class Returning
{
    private const DAYS = 14;

    /**
     * bounces+r12.1f0c93ab.9x.anna=example.org@shop.example, or null when it would be longer than an address may be.
     */
    public static function address(string $way, string $sender, Outgoing $outgoing, int $now): ?string
    {
        [$name, $domain] = explode('@', $outgoing->bounces, 2);
        $at = strrpos($sender, '@');

        if ($at === false) {
            return null;
        }

        $day = base_convert((string) (intdiv($now, 86400) % 1000), 10, 36);
        $real = substr($sender, 0, $at).'='.substr($sender, $at + 1);
        $local = "{$name}+{$way}.".self::sign("{$way}.{$day}.{$real}", $outgoing).".{$day}.{$real}";

        return strlen($local) > 64 ? null : "{$local}@{$domain}";
    }

    /**
     * @return array{way: string, sender: string}|null
     */
    public static function open(string $address, Outgoing $outgoing, int $now): ?array
    {
        $name = preg_quote(explode('@', $outgoing->bounces, 2)[0], '/');

        if (preg_match("/^{$name}\\+([ro]\\d+)\\.([a-z0-9]{8})\\.([a-z0-9]{1,2})\\.(.+)=([^=@]+)@/i", $address, $parts) !== 1) {
            return null;
        }

        $age = (intdiv($now, 86400) % 1000 - (int) base_convert($parts[3], 36, 10) + 1000) % 1000;

        return $age <= self::DAYS && hash_equals(self::sign("{$parts[1]}.{$parts[3]}.{$parts[4]}={$parts[5]}", $outgoing), strtolower($parts[2]))
            ? ['way' => strtolower($parts[1]), 'sender' => "{$parts[4]}@{$parts[5]}"]
            : null;
    }

    private static function sign(string $what, Outgoing $outgoing): string
    {
        // Some servers on the way back write everything in small letters.
        return substr(hash_hmac('sha256', strtolower($what), $outgoing->secret), 0, 8);
    }
}

/**
 * Makes a message one that the shop may send (see the top of this file).
 */
final class Rewriter
{
    /** Said by servers on the way here, true only for them; or orders for ours that nobody outside may give (X-SES-*). */
    private const GONE = [
        'Return-Path', 'Sender', 'DKIM-Signature', 'DomainKey-Signature', 'ARC-*', 'Authentication-Results', 'Received-SPF', 'Bcc', 'Resent-*',
        'Delivered-To', 'X-Original-To', 'Errors-To', 'Bounces-To', 'Return-Receipt-To', 'Disposition-Notification-To', 'Disposition-Notification-Options',
        'X-SES-*', 'X-Spam*', 'X-Rspamd-*', 'Message-ID',
    ];

    /** Amazon SES refuses a message that has one of these twice. */
    private const ONCE = [
        'Accept-Language', 'Archived-At', 'Auto-Submitted', 'Comments', 'Content-Class', 'Content-Description', 'Content-Disposition', 'Content-ID',
        'Content-Language', 'Content-Length', 'Content-Location', 'Content-MD5', 'Content-Transfer-Encoding', 'Content-Type', 'Date', 'Importance',
        'In-Reply-To', 'Keywords', 'List-Archive', 'List-Help', 'List-Id', 'List-Owner', 'List-Post', 'List-Subscribe', 'List-Unsubscribe',
        'List-Unsubscribe-Post', 'MIME-Version', 'Organization', 'Precedence', 'Priority', 'References', 'Sensitivity', 'Subject', 'Thread-Index',
        'Thread-Topic', 'User-Agent',
    ];

    public static function rewrite(Message $message, string $address, string $mailbox, string $sender, Verdict $verdict, Outgoing $outgoing): void
    {
        $writer = Addresses::read((string) $message->value('From'))[0] ?? Addresses::read($sender)[0] ?? null;
        $answers = Addresses::read((string) $message->value('Reply-To'));
        $came = ['From' => $message->value('From'), 'Message-ID' => $message->value('Message-ID'), 'Date' => $message->value('Date')];
        $id = preg_match('/<[^<>\s]+>/', (string) $came['Message-ID'], $ids) === 1 ? $ids[0] : null;
        $references = trim(($message->value('References') ?? $message->value('In-Reply-To') ?? '').' '.$id);

        $message->without(...self::GONE);
        $message->once(self::ONCE);

        foreach (['To', 'Cc'] as $field) {
            $people = Addresses::read(implode(', ', $message->values($field)));
            $people === [] ? $message->without($field) : $message->set($field, Addresses::write($people));
        }

        if ($message->value('To') === null) {
            $message->set('To', $address);
        }

        // An @ in the name would look like somebody pretending to be somebody else.
        $name = $writer === null ? $outgoing->shop : str_replace('@', ' at ', $writer['name'] !== '' ? $writer['name'] : $writer['address']).' via '.$outgoing->shop;
        $message->set('From', Addresses::write([['name' => $name, 'address' => $outgoing->sender]]));
        $message->without('Reply-To');

        if ($answers !== [] || $writer !== null) {
            $message->add('Reply-To', Addresses::write($answers === [] ? [$writer] : $answers));
        }

        // It is another message now, so it gets an ID of its own (Amazon SES would give it one anyway). With the old one
        // among the references, an answer still finds its place in the conversation of whoever wrote.
        $message->set('Message-ID', '<'.bin2hex(random_bytes(16)).strrchr($outgoing->sender, '@').'>');

        if ($references !== '') {
            $message->set('References', (string) preg_replace('/\s+/', "\n ", $references));
        }

        foreach ($came as $field => $value) {
            if ($value !== null) {
                $message->set('X-Original-'.$field, $value);
            }
        }

        if ($verdict->results !== '') {
            $message->set('X-Original-Authentication-Results', $verdict->results);
        }

        if ($verdict->spam) {
            $message->set('X-Spam-Flag', 'YES');
        }

        $message->set('X-Forwarded-For', "{$address} {$mailbox}");
        $message->toAscii();
    }
}

/**
 * The outgoing mail server, so that a test can stand in for it.
 */
interface Relay
{
    /**
     * @param  array{host: string, port: int, encryption: string, username: ?string, password: ?string}  $server
     *
     * @throws NotNow
     * @throws Refused
     */
    public function send(array $server, string $name, string $from, string $to, Message $message): void;
}

/**
 * SMTP with TLS, as far as handing over one message to one recipient needs it. Postfix keeps the message meanwhile, and
 * comes back with it unless the server has said yes or a clear no.
 */
final class SmtpRelay implements Relay
{
    private const SECONDS = 60;

    /** The shop's account or its set-up is at fault, not the message: it waits until somebody has put that right. */
    private const OURS = '/not verified|not authori[sz]ed|access denied|not subscribed|sending (?:is )?(?:paused|suspended|disabled)|authenticat/i';

    /** @var resource */
    private $line;

    public function send(array $server, string $name, string $from, string $to, Message $message): void
    {
        $line = @stream_socket_client(
            ($server['encryption'] === 'ssl' ? 'tls' : 'tcp')."://{$server['host']}:{$server['port']}",
            $number,
            $why,
            self::SECONDS / 2,
            STREAM_CLIENT_CONNECT,
            stream_context_create(['ssl' => ['peer_name' => $server['host']] + self::authorities()]),
        );

        if ($line === false) {
            throw new NotNow("{$server['host']} can't be reached: ".($why !== '' ? $why : 'its certificate is wrong'));
        }

        $this->line = $line;
        stream_set_timeout($line, self::SECONDS);

        try {
            $this->open($server, $name, $from);
            $this->ask("RCPT TO:<{$to}>", 2);
            $this->ask('DATA', 3);
            $this->write((string) preg_replace('/^\./m', '..', $message->header()));

            foreach ($message->body() as $text) {
                $this->write(str_starts_with($text, '.') ? '.'.$text : $text);
            }

            $this->ask('.', 2);
            @fwrite($this->line, "QUIT\r\n");
        } finally {
            @fclose($this->line);
        }
    }

    /**
     * Up to the sender's address, a no is about us and never about the message.
     *
     * @param  array{host: string, port: int, encryption: string, username: ?string, password: ?string}  $server
     */
    private function open(array $server, string $name, string $from): void
    {
        try {
            $this->hear(2);
            $offers = $this->ask("EHLO {$name}", 2);

            if ($server['encryption'] !== 'ssl') {
                $this->ask('STARTTLS', 2);

                // What came along before the encryption could be from anybody on the way (P51).
                if (stream_get_meta_data($this->line)['unread_bytes'] > 0) {
                    throw new NotNow("{$server['host']} said more than it should before the encryption.");
                }

                if (@stream_socket_enable_crypto($this->line, true, STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT) !== true) {
                    throw new NotNow("{$server['host']} has no certificate we trust.");
                }

                $offers = $this->ask("EHLO {$name}", 2);
            }

            if ($server['username'] !== null) {
                if (preg_match('/AUTH[ =].*\bPLAIN\b/i', $offers) === 1) {
                    $this->ask('AUTH PLAIN '.base64_encode("\0{$server['username']}\0{$server['password']}"), 2, 'AUTH PLAIN');
                } else {
                    $this->ask('AUTH LOGIN', 3);
                    $this->ask(base64_encode($server['username']), 3, 'the username');
                    $this->ask(base64_encode((string) $server['password']), 2, 'the password');
                }
            }

            // Letters of other alphabets may stand in the body as they are, where the server takes them (RFC 6152).
            $this->ask("MAIL FROM:<{$from}>".(preg_match('/^\d{3}[ -]8BITMIME\b/mi', $offers) === 1 ? ' BODY=8BITMIME' : ''), 2);
        } catch (Refused $refused) {
            throw new NotNow($refused->getMessage());
        }
    }

    private function ask(string $what, int $expected, ?string $called = null): string
    {
        $this->write($what."\r\n");

        return $this->hear($expected, $called ?? explode(' ', $what)[0]);
    }

    /**
     * The server's answer, all its lines. $expected is the first digit of a yes.
     */
    private function hear(int $expected, string $to = 'the greeting'): string
    {
        $answer = '';

        do {
            $line = fgets($this->line, 4096);

            if ($line === false) {
                throw new NotNow("The outgoing mail server went silent after {$to}.");
            }

            $answer .= $line;
        } while (preg_match('/^\d{3}-/', $line) === 1);

        $said = trim((string) preg_replace('/\s+/', ' ', $answer));

        if (str_starts_with($line, (string) $expected)) {
            return $answer;
        }

        throw str_starts_with($line, '5') && preg_match(self::OURS, $said) !== 1
            ? new Refused($said)
            : new NotNow("The outgoing mail server answered {$to} with: {$said}");
    }

    private function write(string $text): void
    {
        while ($text !== '') {
            $written = @fwrite($this->line, $text);

            if ($written === false || $written === 0) {
                throw new NotNow('The outgoing mail server closed the connection.');
            }

            $text = substr($text, $written);
        }
    }

    /**
     * The system's certificate authorities, or for a test its own.
     *
     * @return array<string, string>
     */
    private static function authorities(): array
    {
        $file = getenv('NORTHNAME_BOX_CA');

        return $file === false || $file === '' ? [] : ['cafile' => $file];
    }
}

/**
 * Sends messages on to the mailboxes customers have chosen.
 */
final class Forwarder
{
    public function __construct(
        private readonly string $folder,
        private readonly Relay $relay,
        private readonly Machine $machine,
        private readonly Notes $notes,
    ) {}

    /**
     * @param  resource  $stream
     */
    public function forward(string $sender, string $id, string $recipient, $stream): void
    {
        $outgoing = Outgoing::read($this->folder);
        $way = Way::find($this->folder, strtolower(explode('+', $id)[0]));

        // The customer took it off after the door had let the message in.
        if ($way === null) {
            return;
        }

        if ($outgoing->relay === null) {
            throw new NotNow('There is no outgoing mail server yet (Settings -> Email).');
        }

        $message = Message::read($stream);
        $verdict = Verdict::of($message, $outgoing->host);
        // The very name that was written to, which matters where one address takes them all.
        $address = str_starts_with($way->address, '*') && str_contains($recipient, '@') ? strtolower($recipient) : $way->address;
        $domain = substr((string) strrchr($way->address, '@'), 1);
        // Now: once the message is rewritten it comes from the shop.
        $from = self::domainOf($message, $sender);
        $tell = fn (string $verdict, ?string $detail = null) => $this->notes->add([
            'route' => $way->id,
            'recipient' => $address,
            'sender_domain' => $from,
            'verdict' => $verdict,
            'detail' => $detail === null ? null : substr($detail, 0, 280),
        ]);

        if (in_array($address, array_map(strtolower(...), $message->values('X-Loop')), true)) {
            $tell('loop');

            return;
        }

        if (! $way->send) {
            $tell('held');

            return;
        }

        $counts = $this->notes->counts();

        // The door closes a little later than the count is full (Agent::limits): what came in meanwhile waits here.
        if ($counts[''] >= $outgoing->total || ($way->token !== 'own' && ($counts[$domain] ?? 0) >= $outgoing->perDomain)) {
            throw new NotNow($domain.' '.Agent::SHARE_USED.'.');
        }

        if ($outgoing->anySender) {
            // The signature of whoever wrote it stays good only while nothing it covers is changed.
            $envelope = $sender === '' ? '' : Returning::address($way->id, $sender, $outgoing, $this->machine->now()) ?? self::bounces($way, $outgoing);
        } else {
            Rewriter::rewrite($message, $address, $way->mailbox, $sender, $verdict, $outgoing);
            $envelope = self::bounces($way, $outgoing);
        }

        $message->add('X-Loop', $address);

        try {
            $this->relay->send($outgoing->relay, $outgoing->host, $envelope, $way->mailbox, $message);
        } catch (Refused $refused) {
            $tell('failed', $refused->getMessage());

            return;
        }

        $this->notes->count($domain);
        $tell($verdict->spam ? 'marked' : 'forwarded', $verdict->spam && $verdict->score !== '' ? 'Spam score '.$verdict->score : null);
    }

    /**
     * Where bounces of this way come back: bounces+token@…
     */
    private static function bounces(Way $way, Outgoing $outgoing): string
    {
        return str_replace('@', '+'.$way->token.'@', $outgoing->bounces);
    }

    /**
     * The domain a message says it is from, for the log.
     */
    private static function domainOf(Message $message, string $sender): string
    {
        $address = Addresses::read((string) $message->value('From'))[0]['address'] ?? $sender;

        return strtolower(substr((string) strrchr($address, '@'), 1));
    }
}

/**
 * Hands mail to the shop itself to the app: answers to support, reports of abuse, bounces.
 */
final class ShopMail
{
    /** The app takes 12 MB, and what isn't text is left out before. */
    private const MOST = 5 * 1024 * 1024;

    public function __construct(
        private readonly string $folder,
        private readonly Api $api,
        private readonly Relay $relay,
        private readonly Machine $machine,
    ) {}

    /**
     * @param  resource  $stream
     */
    public function take(string $sender, string $recipient, $stream): void
    {
        $outgoing = Outgoing::read($this->folder);
        $message = Message::read($stream);
        $verdict = Verdict::of($message, $outgoing->host);
        $bounce = Returning::open($recipient, $outgoing, $this->machine->now());

        // Mail to our bounce address without our signature in it is no bounce of ours.
        if ($bounce !== null && $outgoing->relay !== null && $outgoing->anySender) {
            $copy = tmpfile();
            stream_copy_to_stream($stream, $copy);
            rewind($copy);

            try {
                // Whoever wrote the forwarded message learns that it didn't arrive, as if we weren't there.
                $this->relay->send($outgoing->relay, $outgoing->host, '', $bounce['sender'], $message->withBody($copy));
            } catch (Refused) {
                // Then nobody can be told.
            }

            rewind($copy);
            $message = $message->withBody($copy);
        }

        try {
            $this->api->post('mail', [
                'sender' => $sender,
                'recipient' => $recipient,
                'route' => $bounce['way'] ?? null,
                'authentic' => $verdict->authentic,
                'spam' => $verdict->spam,
                'raw' => base64_encode($message->brief(self::MOST)),
            ]);
        } catch (RuntimeException $problem) {
            // The app understood it and has no use for it: coming back changes nothing.
            if ($problem->getCode() === 422) {
                fwrite(STDERR, $problem->getMessage()."\n");

                return;
            }

            throw $problem;
        }
    }
}

/**
 * @param  list<string>  $arguments
 */
function deliver(array $arguments): int
{
    $folder = (string) (getenv('NORTHNAME_BOX_FOLDER') ?: '/var/lib/northname-box');
    $machine = new RealMachine;
    $sender = trim($arguments[2] ?? '', '<>');

    try {
        switch ($arguments[1] ?? '') {
            case 'forward':
                (new Forwarder($folder, new SmtpRelay, $machine, new Notes($folder, $machine)))->forward($sender, $arguments[3] ?? '', $arguments[4] ?? '', STDIN);

                return 0;
            case 'shop':
                $settings = Settings::read((string) (getenv('NORTHNAME_BOX_CONFIG') ?: '/etc/northname/service-box/mail.env'));
                (new ShopMail($folder, new Api($settings, $machine), new SmtpRelay, $machine))->take($sender, $arguments[3] ?? '', STDIN);

                return 0;
                // The agent asks for these two, because the notes are this user's (P51).
            case 'told':
                (new Notes($folder, $machine))->told((int) ($arguments[2] ?? 0));

                return 0;
            case 'tidy':
                (new Notes($folder, $machine))->tidy();

                return 0;
        }

        fwrite(STDERR, "Usage: mail.php forward <sender> <way> <recipient> | shop <sender> <recipient>, started by Postfix\n");
    } catch (Refused $problem) {
        // Nobody is told: an answer to a stranger's forged address would be spam of our own.
        fwrite(STDERR, $problem->getMessage()."\n");

        return 0;
    } catch (Throwable $problem) {
        fwrite(STDERR, str_replace("\n", ' ', $problem->getMessage())."\n");
    }

    return 75;
}

if (PHP_SAPI === 'cli' && realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    exit(deliver(array_values($_SERVER['argv'] ?? [])));
}
