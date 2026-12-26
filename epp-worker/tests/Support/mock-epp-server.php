<?php

/**
 * A small stateful EPP registry for tests, over real TLS that asks for a client certificate, like Traficom's.
 *
 * It copies what Traficom's test registry did when tried on 2026-09-16: registry-assigned contact IDs, stripped
 * info for another registrar's domain, 2306 for a stale renewal, 2004 for a duplicate DS record, 2305 for a refused
 * transfer, a transfer key needed to change the holder's business ID, and single-kind updates.
 *
 * Started by Tests\Support\MockEppServer as its own process. Prints "LISTENING <port>" once ready, then serves one
 * connection at a time until killed. Events go to a JSON-lines transcript and the registry state to a JSON file;
 * passwords and transfer keys are never written to either, only whether they matched.
 *
 * Options:
 *   --server-pem=FILE --client-fingerprint=FP --username=U --password=P --transcript=FILE --state=FILE
 *   --taken=a.fi,b.fi        names registered by someone else (check says taken, info is stripped)
 *   --foreign=a.fi:KEY       another registrar's domain that can be transferred with KEY
 *   --check-code=CODE        answer every domain check with this result code instead
 *   --close-after=N          in the first session only, drop the connection instead of answering the (N+1)th command
 *   --poll=N                 N messages waiting in the poll queue at start
 */
$options = getopt('', ['server-pem:', 'client-fingerprint:', 'username:', 'password:', 'taken::', 'foreign::', 'check-code::', 'close-after::', 'transcript:', 'state:', 'poll::']);

libxml_use_internal_errors(true);
$optional = static fn (string $name): ?string => isset($options[$name]) && $options[$name] !== '' ? (string) $options[$name] : null;
$checkCode = $optional('check-code') === null ? null : (int) $optional('check-code');
$closeAfter = $optional('close-after') === null ? null : (int) $optional('close-after');
$transcript = (string) $options['transcript'];
$stateFile = (string) $options['state'];

/** What Traficom would email to the present holder; the tests know it, and nobody else ever sees it. */
const HOLDER_KEY = 'Haltijan-Avain-2026!';
const OURS = 'C1000001';
const OTHER = 'C9999999';

$registry = ['domains' => [], 'contacts' => [], 'hosts' => [], 'poll' => [], 'next_contact' => 5195177];

foreach (array_filter(explode(',', (string) $optional('taken'))) as $name) {
    $registry['domains'][$name] = ['sponsor' => OTHER, 'registrant' => 'C1', 'ns' => [], 'expires' => '2030-01-01T12:00:00', 'key' => null, 'ds' => []];
}

foreach (array_filter(explode(',', (string) $optional('foreign'))) as $entry) {
    [$name, $key] = explode(':', $entry, 2);
    // One whose name starts with "keeps-" keeps its nameservers when it changes registrars; the others lose them.
    $registry['domains'][$name] = ['sponsor' => OTHER, 'registrant' => 'C1', 'ns' => str_starts_with($name, 'keeps-') ? ['ns1.old.example', 'ns2.old.example'] : [], 'expires' => '2028-03-01T10:00:00', 'key' => $key, 'ds' => []];
}

for ($i = 1; $i <= (int) $optional('poll'); $i++) {
    $registry['poll'][] = ['id' => sprintf('00000000-0000-4000-8000-%012d', $i), 'date' => '2026-09-16T12:0'.($i % 10).':00.5', 'text' => $i === 1 ? 'Domain transferred' : 'Contact updated', 'object' => $i === 1 ? 'siirretty.fi' : 'C51000'.$i];
}

$record = static function (array $event) use ($transcript): void {
    file_put_contents($transcript, json_encode($event, JSON_UNESCAPED_SLASHES)."\n", FILE_APPEND | LOCK_EX);
};

$save = static function () use (&$registry, $stateFile): void {
    $public = $registry;

    foreach ($public['domains'] as $name => $domain) {
        $public['domains'][$name]['key'] = $domain['key'] === null ? null : 'set';
        $public['domains'][$name]['holder_key'] = isset($domain['holder_key']) ? 'emailed' : null;
    }

    // In one step, so that nobody ever reads half of it.
    file_put_contents($stateFile.'.new', json_encode($public, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT));
    rename($stateFile.'.new', $stateFile);
};
$save();

$server = stream_socket_server('tls://127.0.0.1:0', $errorNumber, $errorText, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, stream_context_create(['ssl' => [
    'local_cert' => (string) $options['server-pem'],
    'verify_peer' => true,
    'verify_peer_name' => false,
    'allow_self_signed' => true,
    'capture_peer_cert' => true,
    'crypto_method' => STREAM_CRYPTO_METHOD_TLSv1_2_SERVER | STREAM_CRYPTO_METHOD_TLSv1_3_SERVER,
]]));

if ($server === false) {
    fwrite(STDERR, "cannot listen: {$errorText}\n");
    exit(1);
}

$port = (int) substr((string) strrchr((string) stream_socket_get_name($server, false), ':'), 1);
fwrite(STDOUT, "LISTENING {$port}\n");
fflush(STDOUT);

$x = static fn (string $value): string => htmlspecialchars($value, ENT_XML1 | ENT_QUOTES);
$epp = static fn (string $inner): string => '<?xml version="1.0" encoding="UTF-8" standalone="no"?><epp xmlns="urn:ietf:params:xml:ns:epp-1.0" xmlns:obj="urn:ietf:params:xml:ns:obj-1.0">'.$inner.'</epp>';

$greeting = $epp('<greeting><svID>Mock EPP</svID><svDate>'.gmdate('Y-m-d\TH:i:s.0\Z').'</svDate><svcMenu><version>1.0</version><lang>en</lang>'
    .'<objURI>urn:ietf:params:xml:ns:contact-1.0</objURI><objURI>urn:ietf:params:xml:ns:nsset-1.2</objURI><objURI>urn:ietf:params:xml:ns:domain-1.0</objURI>'
    .'<svcExtension><extURI>urn:ietf:params:xml:ns:secDNS-1.1</extURI><extURI>urn:ietf:params:xml:ns:domain-ext-1.0</extURI></svcExtension>'
    .'</svcMenu></greeting>');

$transaction = 0;
$result = static function (int $code, string $message, string $clientTransactionId, string $data = '') use ($epp, $x, &$transaction): string {
    $transaction++;

    return $epp('<response><result code="'.$code.'"><msg>'.$x($message).'</msg></result>'.$data
        .'<trID><clTRID>'.$x($clientTransactionId).'</clTRID><svTRID>MOCK-'.$transaction.'</svTRID></trID></response>');
};

$send = static function ($connection, string $xml): void {
    fwrite($connection, pack('N', strlen($xml) + 4).$xml);
};

$receive = static function ($connection): ?string {
    $read = static function (int $bytes) use ($connection): ?string {
        $buffer = '';

        while (strlen($buffer) < $bytes) {
            $chunk = fread($connection, $bytes - strlen($buffer));

            if ($chunk === false || $chunk === '') {
                return null;
            }

            $buffer .= $chunk;
        }

        return $buffer;
    };

    $header = $read(4);

    if ($header === null) {
        return null;
    }

    $length = unpack('N', $header)[1] - 4;

    return $length > 0 ? $read($length) : '';
};

$texts = static function (DOMXPath $xpath, string $query, ?DOMNode $context = null): array {
    $values = [];

    foreach ($xpath->query($query, $context) ?: [] as $node) {
        $values[] = trim($node->textContent);
    }

    return $values;
};

$text = static fn (DOMXPath $xpath, string $query, ?DOMNode $context = null): string => $texts($xpath, $query, $context)[0] ?? '';

/**
 * The nameservers in a <domain:ns>: hostObj names, and hostAttr names whose addresses become host objects.
 */
$nameservers = static function (DOMXPath $xpath, DOMNode $ns) use (&$registry, $texts): array {
    $names = $texts($xpath, 'domain:hostObj', $ns);

    foreach ($xpath->query('domain:hostAttr', $ns) ?: [] as $attribute) {
        $name = strtolower($texts($xpath, 'domain:hostName', $attribute)[0] ?? '');
        $registry['hosts'][$name] = $texts($xpath, 'domain:hostAddr', $attribute);
        $names[] = $name;
    }

    return array_map('strtolower', $names);
};

$sessions = 0;

while (true) {
    $connection = @stream_socket_accept($server, -1);

    if ($connection === false) {
        $record(['event' => 'handshake_failed']);

        continue;
    }

    stream_set_timeout($connection, 30);
    $peer = stream_context_get_params($connection)['options']['ssl']['peer_certificate'] ?? null;
    $fingerprint = $peer === null ? null : openssl_x509_fingerprint($peer, 'sha256');
    $record(['event' => 'connected', 'client_certificate' => $fingerprint]);

    if ($peer === null) {
        // Traficom authorises by account AND certificate: no certificate, no session.
        fclose($connection);

        continue;
    }

    $send($connection, $greeting);
    $loggedIn = false;
    $commands = 0;
    $sessions++;

    while (($xml = $receive($connection)) !== null) {
        $document = new DOMDocument;

        if (! $document->loadXML($xml)) {
            $record(['event' => 'bad_xml']);

            break;
        }

        $xpath = new DOMXPath($document);
        $xpath->registerNamespace('epp', 'urn:ietf:params:xml:ns:epp-1.0');
        $xpath->registerNamespace('domain', 'urn:ietf:params:xml:ns:domain-1.0');
        $xpath->registerNamespace('contact', 'urn:ietf:params:xml:ns:contact-1.0');
        $xpath->registerNamespace('host', 'urn:ietf:params:xml:ns:host-1.0');
        $xpath->registerNamespace('secDNS', 'urn:ietf:params:xml:ns:secDNS-1.1');
        $tr = $text($xpath, '/epp:epp/epp:command/epp:clTRID');
        $has = static fn (string $query): bool => ($xpath->query($query)?->length ?? 0) > 0;
        // Written down before it is answered: whoever has the answer may look at once.
        $reply = static function (int $code, string $message, string $data = '') use ($send, $connection, $result, $tr, $save): void {
            $save();
            $send($connection, $result($code, $message, $tr, $data));
        };

        if ($has('/epp:epp/epp:hello')) {
            $record(['event' => 'hello']);
            $send($connection, $greeting);

            continue;
        }

        if ($closeAfter !== null && $sessions === 1 && $commands >= $closeAfter) {
            $record(['event' => 'dropped']);

            break;
        }

        $commands++;
        $c = '/epp:epp/epp:command';

        if ($has("{$c}/epp:login")) {
            $username = $text($xpath, "{$c}/epp:login/epp:clID");
            $passwordOk = hash_equals((string) $options['password'], $text($xpath, "{$c}/epp:login/epp:pw"));
            $certificateOk = $fingerprint === $options['client-fingerprint'];
            $loggedIn = $username === $options['username'] && $passwordOk && $certificateOk;

            $record([
                'event' => 'login',
                'username' => $username,
                'password_ok' => $passwordOk,
                'certificate_ok' => $certificateOk,
                'uris' => $texts($xpath, "{$c}/epp:login/epp:svcs//*[local-name()=\"objURI\" or local-name()=\"extURI\"]"),
                'cltrid' => $tr,
                'accepted' => $loggedIn,
            ]);
            $loggedIn ? $reply(1000, 'Command completed successfully') : $reply(2200, 'Authentication error');

            continue;
        }

        if ($has("{$c}/epp:logout")) {
            $record(['event' => 'logout']);
            $reply(1500, 'Command completed successfully; ending session');

            break;
        }

        if (! $loggedIn) {
            $record(['event' => 'refused_before_login']);
            $reply(2002, 'Command use error');

            continue;
        }

        $ours = static fn (string $name): bool => ($registry['domains'][$name]['sponsor'] ?? null) === OURS;

        // ---- domain:check
        if ($has("{$c}/epp:check/domain:check")) {
            $names = $texts($xpath, "{$c}/epp:check/domain:check/domain:name");
            $record(['event' => 'check', 'domains' => $names, 'cltrid' => $tr]);

            if ($checkCode !== null) {
                $reply($checkCode, 'Forced by the test');

                continue;
            }

            $entries = '';

            foreach ($names as $name) {
                $entries .= isset($registry['domains'][$name])
                    ? '<domain:cd><domain:name avail="0">'.$x($name).'</domain:name><domain:reason>In use</domain:reason></domain:cd>'
                    : '<domain:cd><domain:name avail="1">'.$x($name).'</domain:name></domain:cd>';
            }

            $reply(1000, 'Command completed successfully', '<resData><domain:chkData xmlns:domain="urn:ietf:params:xml:ns:domain-1.0">'.$entries.'</domain:chkData></resData>');

            continue;
        }

        // ---- domain:info
        if ($has("{$c}/epp:info/domain:info")) {
            $name = strtolower($text($xpath, "{$c}/epp:info/domain:info/domain:name"));
            $record(['event' => 'domain_info', 'domain' => $name]);
            $domain = $registry['domains'][$name] ?? null;

            if ($domain === null) {
                $reply(2303, 'Object does not exist');

                continue;
            }

            if (! $ours($name)) {
                $reply(1000, 'Command completed successfully', '<resData><domain:infData xmlns:domain="urn:ietf:params:xml:ns:domain-1.0"><domain:name>'.$x($name).'</domain:name><domain:clID>'.OTHER.'</domain:clID></domain:infData></resData>');

                continue;
            }

            $ns = implode('', array_map(fn (string $host): string => '<domain:hostObj>'.$x($host).'</domain:hostObj>', $domain['ns']));
            $ds = implode('', array_map(fn (array $d): string => '<dsData><keyTag>'.$d['key_tag'].'</keyTag><alg>'.$d['alg'].'</alg><digestType>'.$d['digest_type'].'</digestType><digest>'.$d['digest'].'</digest></dsData>', $domain['ds']));

            $reply(1000, 'Command completed successfully', '<resData><domain:infData xmlns:domain="urn:ietf:params:xml:ns:domain-1.0">'
                .'<domain:name>'.$x($name).'</domain:name><domain:registrylock>0</domain:registrylock><domain:autorenew>0</domain:autorenew>'
                .'<domain:status s="Granted"/><domain:registrant>'.$x($domain['registrant']).'</domain:registrant>'
                .($ns === '' ? '<domain:ns/>' : '<domain:ns>'.$ns.'</domain:ns>')
                .'<domain:clID>'.OURS.'</domain:clID><domain:crID>'.OURS.'</domain:crID>'
                .'<domain:crDate>2026-09-16T19:51:31.78</domain:crDate><domain:exDate>'.$domain['expires'].'</domain:exDate>'
                .'<domain:trDate>0001-01-01T00:00:00</domain:trDate>'
                .($domain['key'] === null ? '<domain:authInfo/>' : '<domain:authInfo><domain:pw>'.$x($domain['key']).'</domain:pw></domain:authInfo>')
                .'</domain:infData></resData>'
                .($ds === '' ? '' : '<extension><infData xmlns="urn:ietf:params:xml:ns:secDNS-1.1">'.$ds.'</infData></extension>'));

            continue;
        }

        // ---- domain:create
        if ($has("{$c}/epp:create/domain:create")) {
            $base = "{$c}/epp:create/domain:create";
            $name = strtolower($text($xpath, "{$base}/domain:name"));
            $registrant = $text($xpath, "{$base}/domain:registrant");
            $years = (int) $text($xpath, "{$base}/domain:period");
            $nsNode = $xpath->query("{$base}/domain:ns")?->item(0);
            $record(['event' => 'domain_create', 'domain' => $name, 'registrant' => $registrant, 'years' => $years]);

            if (preg_match('/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\.fi$/', $name) !== 1) {
                $reply(2005, 'Parameter value syntax error: Invalid domain name.');
            } elseif (isset($registry['domains'][$name])) {
                $reply(2302, 'Object exists');
            } elseif (! isset($registry['contacts'][$registrant])) {
                $reply(2303, 'Object does not exist');
            } elseif ($years < 1) {
                $reply(2003, 'Required parameter missing: period.');
            } else {
                $expires = (new DateTimeImmutable('2026-09-16T19:51:31.78'))->modify("+{$years} years")->format('Y-m-d\TH:i:s.v');
                $registry['domains'][$name] = [
                    'sponsor' => OURS,
                    'registrant' => $registrant,
                    'ns' => $nsNode === null ? [] : $nameservers($xpath, $nsNode),
                    'expires' => $expires,
                    'key' => null,
                    'ds' => [],
                ];
                $reply(1000, 'Command completed successfully', '<resData><domain:creData xmlns:domain="urn:ietf:params:xml:ns:domain-1.0"><domain:name>'.$x($name).'</domain:name><domain:crDate>2026-09-16T19:51:31.78</domain:crDate><domain:exDate>'.$expires.'</domain:exDate></domain:creData></resData>');
            }

            continue;
        }

        // ---- domain:renew
        if ($has("{$c}/epp:renew/domain:renew")) {
            $base = "{$c}/epp:renew/domain:renew";
            $name = strtolower($text($xpath, "{$base}/domain:name"));
            $current = $text($xpath, "{$base}/domain:curExpDate");
            $years = (int) $text($xpath, "{$base}/domain:period");
            $record(['event' => 'domain_renew', 'domain' => $name, 'current_expiry' => $current, 'years' => $years]);

            if (! $ours($name)) {
                $reply(2303, 'Object does not exist');
            } elseif (substr($registry['domains'][$name]['expires'], 0, 10) !== $current) {
                $reply(2306, 'Parameter value policy error: Incorrect expiration date.');
            } else {
                $registry['domains'][$name]['expires'] = (new DateTimeImmutable($registry['domains'][$name]['expires']))->modify("+{$years} years")->format('Y-m-d\TH:i:s.v');
                $reply(1000, 'Command completed successfully', '<resData><domain:renData xmlns:domain="urn:ietf:params:xml:ns:domain-1.0"><domain:name>'.$x($name).'</domain:name><domain:exDate>'.$registry['domains'][$name]['expires'].'</domain:exDate></domain:renData></resData>');
            }

            continue;
        }

        // ---- domain:transfer
        if ($has("{$c}/epp:transfer/domain:transfer")) {
            $base = "{$c}/epp:transfer/domain:transfer";
            $name = strtolower($text($xpath, "{$base}/domain:name"));
            $key = $text($xpath, "{$base}/domain:authInfo/domain:pw");
            $op = $xpath->query("{$c}/epp:transfer")?->item(0)?->attributes?->getNamedItem('op')?->nodeValue;
            $domain = $registry['domains'][$name] ?? null;
            $record(['event' => 'domain_transfer', 'domain' => $name, 'op' => $op, 'key_ok' => $domain !== null && $domain['key'] !== null && hash_equals($domain['key'], $key)]);

            if ($op !== 'request' || $key === '') {
                $reply(2003, 'Required parameter missing: pw.. pw.');
            } elseif ($domain === null) {
                $reply(2303, 'Object does not exist');
            } elseif ($ours($name) || $domain['key'] === null || ! hash_equals($domain['key'], $key)) {
                $reply(2305, 'Object association prohibits operation');
            } else {
                $registry['domains'][$name]['sponsor'] = OURS;
                $registry['domains'][$name]['key'] = null;
                $registry['domains'][$name]['ds'] = [];
                $reply(1000, 'Command completed successfully', '<resData><obj:trnData><obj:name>'.$x($name).'</obj:name><obj:trStatus>Transferred</obj:trStatus><obj:reID>'.OURS.'</obj:reID><obj:acID>'.OTHER.'</obj:acID></obj:trnData></resData>');
            }

            continue;
        }

        // ---- domain:update (one kind of change at a time)
        if ($has("{$c}/epp:update/domain:update")) {
            $base = "{$c}/epp:update/domain:update";
            $name = strtolower($text($xpath, "{$base}/domain:name"));
            $kinds = array_values(array_filter([
                $has("{$base}/domain:add/domain:ns") || $has("{$base}/domain:rem/domain:ns") ? 'nameservers' : null,
                $has("{$base}/domain:chg/domain:registrant") ? 'registrant' : null,
                $has("{$base}/domain:chg/domain:authInfo/domain:pwregistranttransfer") && ! $has("{$base}/domain:chg/domain:registrant") ? 'holder_key' : null,
                $has("{$base}/domain:chg/domain:authInfo/domain:pw") || $has("{$base}/domain:rem/domain:authInfo") ? 'transfer_key' : null,
                $has("{$c}/epp:extension/secDNS:update") ? 'ds' : null,
                $has("{$base}/domain:add/domain:status") ? 'status' : null,
            ]));
            $record(['event' => 'domain_update', 'domain' => $name, 'kinds' => $kinds]);

            if (! $ours($name)) {
                $reply(2303, 'Object does not exist');
            } elseif (count($kinds) !== 1 || $kinds === ['status']) {
                $reply(2005, 'Parameter value syntax error: Invalid update.. (Invalid update.)');
            } elseif ($kinds === ['nameservers']) {
                $remove = [];

                foreach ($xpath->query("{$base}/domain:rem/domain:ns") ?: [] as $node) {
                    $remove = array_merge($remove, $nameservers($xpath, $node));
                }

                $add = [];

                foreach ($xpath->query("{$base}/domain:add/domain:ns") ?: [] as $node) {
                    $add = array_merge($add, $nameservers($xpath, $node));
                }

                $registry['domains'][$name]['ns'] = array_values(array_unique(array_merge(array_diff($registry['domains'][$name]['ns'], $remove), $add)));
                $reply(1000, 'Command completed successfully');
            } elseif ($kinds === ['registrant']) {
                $new = $text($xpath, "{$base}/domain:chg/domain:registrant");
                $old = $registry['contacts'][$registry['domains'][$name]['registrant']] ?? null;
                $replacement = $registry['contacts'][$new] ?? null;
                $holderKey = $text($xpath, "{$base}/domain:chg/domain:authInfo/domain:pwregistranttransfer");
                $another = $replacement !== null && ($old === null || $old['type'] !== $replacement['type'] || $old['register'] !== $replacement['register']);

                if ($replacement === null) {
                    $reply(2303, 'Object does not exist');
                } elseif ($another && $holderKey === '') {
                    $reply(2003, 'Required parameter missing: transferkey.');
                } elseif ($another && ! hash_equals((string) ($registry['domains'][$name]['holder_key'] ?? ''), $holderKey)) {
                    $reply(2202, 'Invalid authorization information');
                } else {
                    $registry['domains'][$name]['registrant'] = $new;
                    unset($registry['domains'][$name]['holder_key']);
                    $reply(1000, 'Command completed successfully');
                }
            } elseif ($kinds === ['holder_key']) {
                $registry['domains'][$name]['holder_key'] = HOLDER_KEY;
                $reply(1000, 'Command completed successfully');
            } elseif ($kinds === ['transfer_key']) {
                $registry['domains'][$name]['key'] = $has("{$base}/domain:chg/domain:authInfo")
                    ? $text($xpath, "{$base}/domain:chg/domain:authInfo/domain:pw")
                    : null;
                $reply(1000, 'Command completed successfully');
            } else {
                $operation = $has("{$c}/epp:extension/secDNS:update/secDNS:add") ? 'add' : 'rem';
                $ds = [
                    'key_tag' => (int) $text($xpath, "{$c}/epp:extension/secDNS:update/secDNS:{$operation}/secDNS:dsData/secDNS:keyTag"),
                    'alg' => (int) $text($xpath, "{$c}/epp:extension/secDNS:update/secDNS:{$operation}/secDNS:dsData/secDNS:alg"),
                    'digest_type' => (int) $text($xpath, "{$c}/epp:extension/secDNS:update/secDNS:{$operation}/secDNS:dsData/secDNS:digestType"),
                    'digest' => $text($xpath, "{$c}/epp:extension/secDNS:update/secDNS:{$operation}/secDNS:dsData/secDNS:digest"),
                ];
                $existing = $registry['domains'][$name]['ds'];

                if ($operation === 'add' && in_array($ds, $existing, false)) {
                    $reply(2004, 'Parameter value range error');
                } else {
                    $registry['domains'][$name]['ds'] = $operation === 'add'
                        ? [...$existing, $ds]
                        : array_values(array_filter($existing, fn (array $d): bool => $d != $ds));
                    $reply(1000, 'Command completed successfully');
                }
            }

            continue;
        }

        // ---- contact:create / contact:update / contact:info
        if ($has("{$c}/epp:create/contact:create") || $has("{$c}/epp:update/contact:update")) {
            $creating = $has("{$c}/epp:create/contact:create");
            $base = $creating ? "{$c}/epp:create/contact:create" : "{$c}/epp:update/contact:update/contact:chg";
            $id = $creating ? null : $text($xpath, "{$c}/epp:update/contact:update/contact:id");
            $type = $text($xpath, "{$base}/contact:type");
            $postal = "{$base}/contact:postalInfo";
            $finnish = $text($xpath, "{$postal}/contact:isfinnish") === '1';
            $missing = match (true) {
                $type === '' => 'Contact type missing',
                $creating && $text($xpath, "{$base}/contact:role") !== '5' => 'role',
                $type === '0' && ($text($xpath, "{$postal}/contact:firstname") === '' || $text($xpath, "{$postal}/contact:lastname") === '') => 'name',
                $type === '0' && $finnish && preg_match('/^\d{6}[-+A]\d{3}[0-9A-Y]$/', $text($xpath, "{$postal}/contact:identity")) !== 1 => 'identity',
                $type === '0' && ! $finnish && $text($xpath, "{$postal}/contact:birthDate") === '' => 'birthDate',
                $type !== '0' && ($text($xpath, "{$postal}/contact:org") === '' || $text($xpath, "{$postal}/contact:registernumber") === '') => 'registernumber',
                $text($xpath, "{$postal}/contact:addr/contact:street") === '' => 'street',
                $text($xpath, "{$base}/contact:legalemail") === '' => 'legalemail',
                default => null,
            };
            $record(['event' => $creating ? 'contact_create' : 'contact_update', 'id' => $id, 'type' => $type, 'finnish' => $finnish, 'refused' => $missing]);

            if ($missing !== null) {
                $reply(2003, "Required parameter missing: {$missing}.");
            } elseif (! $creating && ($registry['contacts'][$id]['sponsor'] ?? null) !== OURS) {
                $reply(2303, 'Object does not exist');
            } else {
                $id ??= 'C'.$registry['next_contact']++;
                $registry['contacts'][$id] = [
                    'sponsor' => OURS,
                    'type' => $type,
                    'register' => $text($xpath, "{$postal}/contact:registernumber"),
                    'street' => $text($xpath, "{$postal}/contact:addr/contact:street"),
                    'postcode' => $text($xpath, "{$postal}/contact:addr/contact:pc"),
                    'phone' => $text($xpath, "{$base}/contact:voice"),
                ];
                $reply(1000, 'Command completed successfully', $creating ? '<resData><contact:creData xmlns:contact="urn:ietf:params:xml:ns:contact-1.0"><contact:id>'.$id.'</contact:id><contact:crDate>2026-09-16T19:50:15.72+03:00</contact:crDate></contact:creData></resData>' : '');
            }

            continue;
        }

        // ---- host:info / host:update
        if ($has("{$c}/epp:info/host:info")) {
            $name = strtolower($text($xpath, "{$c}/epp:info/host:info/host:name"));
            $record(['event' => 'host_info', 'host' => $name]);

            if (! isset($registry['hosts'][$name])) {
                $reply(2303, 'Object does not exist');

                continue;
            }

            $addresses = implode('', array_map(fn (string $ip): string => '<host:addr ip="'.(str_contains($ip, ':') ? 'v6' : 'v4').'">'.$x($ip).'</host:addr>', $registry['hosts'][$name]));
            $reply(1000, 'Command completed successfully', '<resData><host:infData xmlns:host="urn:ietf:params:xml:ns:host-1.0"><host:name>'.$x($name).'</host:name>'.$addresses.'<host:clID>'.OURS.'</host:clID></host:infData></resData>');

            continue;
        }

        if ($has("{$c}/epp:update/host:update")) {
            $name = strtolower($text($xpath, "{$c}/epp:update/host:update/host:name"));
            $add = $texts($xpath, "{$c}/epp:update/host:update/host:add/host:addr");
            $remove = $texts($xpath, "{$c}/epp:update/host:update/host:rem/host:addr");
            $record(['event' => 'host_update', 'host' => $name, 'add' => $add, 'remove' => $remove]);
            $registry['hosts'][$name] = array_values(array_unique(array_merge(array_diff($registry['hosts'][$name] ?? [], $remove), $add)));
            $reply(1000, 'Command completed successfully');

            continue;
        }

        // ---- poll
        if ($has("{$c}/epp:poll")) {
            $op = $xpath->query("{$c}/epp:poll")?->item(0)?->attributes?->getNamedItem('op')?->nodeValue;

            if ($op === 'ack') {
                $id = (string) $xpath->query("{$c}/epp:poll")?->item(0)?->attributes?->getNamedItem('msgID')?->nodeValue;
                $before = count($registry['poll']);
                $registry['poll'] = array_values(array_filter($registry['poll'], fn (array $m): bool => $m['id'] !== $id));
                $record(['event' => 'poll_ack', 'id' => $id]);
                $count = count($registry['poll']);
                $before === $count
                    ? $reply(2303, 'Object does not exist')
                    : $reply(1000, 'Command completed successfully', '<msgQ count="'.$count.'" id="'.$x($id).'"/>');

                continue;
            }

            $record(['event' => 'poll_req']);
            $message = $registry['poll'][0] ?? null;

            $message === null
                ? $reply(1300, 'Command completed successfully; no messages')
                : $reply(1301, 'Command completed successfully; ack to dequeue', '<msgQ count="'.count($registry['poll']).'" id="'.$message['id'].'"><qDate>'.$message['date'].'</qDate><msg>'.$x($message['text']).'</msg></msgQ>'
                    .'<resData><obj:trnData><obj:name>'.$x($message['object']).'</obj:name></obj:trnData></resData>');

            continue;
        }

        $record(['event' => 'unimplemented']);
        $reply(2101, 'Unimplemented command');
    }

    @fclose($connection);
    $record(['event' => 'closed']);
}
