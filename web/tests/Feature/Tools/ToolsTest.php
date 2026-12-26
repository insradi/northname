<?php

use App\Dns\Fake\FakeDnsProvider;
use App\Enums\DnssecValidation;
use App\Health\Checks\SpfLookups;
use App\Health\Dns\DnsAnswer;
use App\Health\Dns\DnsLookup;
use App\Health\Dns\DnsRecordLine;
use App\Health\Dns\FakeDnsLookup;
use App\Health\HealthContext;
use App\Health\Tls\FakeTlsProbe;
use App\Models\AuditLog;
use App\Models\Tld;
use App\Privacy\IpAddress;
use App\Tools\NameInput;
use App\Tools\Tool;
use App\Tools\ToolTexts;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/*
 * P70: the free tools. Nothing here asks the real DNS or a real registry.
 */

beforeEach(function () {
    storefrontCatalogue();
    $this->dns = new FakeDnsLookup;
    app()->instance(DnsLookup::class, $this->dns);
    strangersDomain($this->dns);
});

/**
 * Somebody else's domain, example.com: two nameservers of its own that agree, a website, mail with SPF and DMARC, and a DS record
 * at the registry that belongs to its key.
 */
function strangersDomain(FakeDnsLookup $dns, string $name = 'example.com'): void
{
    $soa = 'ns1.host.example. hostmaster.host.example. 7 10800 3600 604800 3600';
    $key = FakeDnsProvider::keyFor($name);

    $dns->onResolver($name, 'SOA', FakeDnsLookup::answer($name, ['SOA' => [$soa]]));
    $dns->onResolver($name, 'NS', FakeDnsLookup::answer($name, ['NS' => ['ns1.host.example.', 'ns2.host.example.']]));
    $dns->onResolver('com', 'SOA', FakeDnsLookup::answer('com', ['SOA' => ['a.gtld-servers.net. nstld.verisign-grs.com. 1 1800 900 604800 900']]));
    $dns->onResolver('com', 'NS', FakeDnsLookup::answer('com', ['NS' => ['a.gtld-servers.net.']]));
    $dns->onResolver('a.gtld-servers.net', 'A', FakeDnsLookup::answer('a.gtld-servers.net', ['A' => ['192.5.6.30']]));
    $dns->onServer('192.5.6.30', $name, 'NS', FakeDnsLookup::answer($name, ['NS' => ['ns1.host.example.', 'ns2.host.example.']], false, 'authority'));
    $dns->onServer('192.5.6.30', $name, 'DS', FakeDnsLookup::answer($name, ['DS' => ["{$key->ds->keyTag} {$key->ds->algorithm} {$key->ds->digestType} {$key->ds->digest}"]]));
    $dns->validates($name, DnssecValidation::Secure);

    foreach (['ns1.host.example' => '93.184.216.1', 'ns2.host.example' => '93.184.216.2'] as $host => $address) {
        $dns->onResolver($host, 'A', FakeDnsLookup::answer($host, ['A' => [$address]]));

        foreach (['SOA' => [$soa], 'NS' => ['ns1.host.example.', 'ns2.host.example.'], 'A' => ['93.184.216.34'], 'AAAA' => [], 'CNAME' => [], 'CAA' => [], 'MX' => ['10 mail.example.com.'], 'TXT' => ['"v=spf1 mx -all"'], 'DNSKEY' => [$key->dnskey->presentation()]] as $type => $data) {
            $dns->onServer($address, $name, $type, FakeDnsLookup::answer($name, [$type => $data]));
        }
    }

    $dns->onResolver($name, 'MX', FakeDnsLookup::answer($name, ['MX' => ['10 mail.example.com.']]));
    $dns->onResolver('mail.example.com', 'A', FakeDnsLookup::answer('mail.example.com', ['A' => ['93.184.216.35']]));
    $dns->onResolver($name, 'TXT', FakeDnsLookup::answer($name, ['TXT' => ['"v=spf1 mx -all"']]));
    $dns->onResolver("_dmarc.{$name}", 'TXT', FakeDnsLookup::answer("_dmarc.{$name}", ['TXT' => ['"v=DMARC1; p=quarantine"']]));
}

function toolPage(string $address, int $status = 200): string
{
    return readable(test()->get($address)->assertStatus($status)->content());
}

/**
 * The registries' list as IANA has it, with a server that lets a browser ask and one that doesn't.
 */
function rdapList(): void
{
    Http::fake(['data.iana.org/*' => Http::response(['services' => [
        [['com'], ['https://rdap.com-registry.example/v1/']],
        [['fi'], ['https://rdap.fi/rdap/rdap/']],
        [['uk'], ['https://rdap.uk-registry.example/uk/']],
    ]])]);
}

it('takes whatever people paste as a name', function (string $typed, ?string $name) {
    expect(NameInput::host($typed))->toBe($name);
})->with([
    [' Example.COM. ', 'example.com'],
    ['https://www.example.com:8443/path?q=1#top', 'www.example.com'],
    ['mailto:anna@example.com', 'example.com'],
    ['Anna.Virtanen@Example.com', 'example.com'],
    ['_dmarc.example.com', '_dmarc.example.com'],
    ['selector1._domainkey.example.com', 'selector1._domainkey.example.com'],
    ['pääkaupunki.fi', 'xn--pkaupunki-v2aa.fi'],
    ['example.co.uk', 'example.co.uk'],
    ['example', null],
    ['', null],
    ['192.0.2.1', null],
    ['-example.com', null],
    ['exa mple.com', null],
    ['+short.example.com', null],
    ['@8.8.8.8 example.com', null],
    ['example.com;id', null],
    ['example..com', null],
    [str_repeat('a', 64).'.com', null],
    [str_repeat('a.', 130).'com', null],
]);

it('knows what an IP address is called in the DNS, and leaves private ones alone', function () {
    expect(NameInput::reverse('93.184.216.34'))->toBe('34.216.184.93.in-addr.arpa')
        ->and(NameInput::reverse('2620:0:2d0:125::1'))->toBe('1.0.0.0.0.0.0.0.0.0.0.0.0.0.0.0.5.2.1.0.0.d.2.0.0.0.0.0.0.2.6.2.ip6.arpa')
        ->and(NameInput::reverse('10.77.0.1'))->toBeNull()
        ->and(NameInput::reverse('127.0.0.1'))->toBeNull()
        ->and(NameInput::reverse('::1'))->toBeNull()
        ->and(NameInput::reverse('example.com'))->toBeNull();
});

it('opens every tool in every language, without looking anything up', function (string $locale) {
    foreach (Tool::cases() as $tool) {
        $this->get("/{$locale}/tools/{$tool->value}")->assertOk()->assertSee('rel="canonical" href="'.url("/{$locale}/tools/{$tool->value}").'"', false)->assertDontSee('content="noindex"', false);
        $this->get("/{$locale}/tools")->assertSee('href="'.url("/{$locale}/tools/{$tool->value}").'"', false);
    }

    expect($this->dns->asked)->toBe([]);
})->with(['en', 'fi', 'sv']);

it('shows the records of a name from its own nameservers, and what each of them says', function () {
    $page = toolPage('/en/tools/dns?name=https://EXAMPLE.com/');

    expect($page)->toContain('The records of example.com')
        ->toContain('Read just now from the domain’s own nameservers.')
        ->toContain('example.com A 93.184.216.34 1 hour')
        ->toContain('example.com MX 10 mail.example.com 1 hour')
        ->toContain('example.com TXT v=spf1 mx -all 1 hour')
        ->toContain('ns1.host.example 93.184.216.1 Gives this answer')
        ->toContain('ns2.host.example 93.184.216.2 Gives this answer')
        ->not->toContain('They don’t all say the same');

    // A look-up is made for one reader, not for search engines.
    $this->get('/en/tools/dns?name=example.com')->assertSee('<meta name="robots" content="noindex">', false)->assertDontSee('rel="canonical"', false);

    // What a resolver has left of an answer's time is said roughly, a nameserver's own time exactly.
    expect(array_map(ToolTexts::remembered(...), [20979, 194, 115, 3600, 5400, 200001]))->toBe(['6 hours', '3 minutes', '115 seconds', '1 hour', '90 minutes', '2 days']);
});

it('says when the nameservers disagree, are silent or don’t have the domain', function () {
    $this->dns->onResolver('example.com', 'NS', FakeDnsLookup::answer('example.com', ['NS' => ['ns1.host.example.', 'ns2.host.example.', 'ns3.host.example.', 'ns4.host.example.', 'ns5.host.example.']]));
    $this->dns->onResolver('ns3.host.example', 'A', FakeDnsLookup::answer('ns3.host.example', ['A' => ['93.184.216.3']]));
    $this->dns->onResolver('ns4.host.example', 'A', FakeDnsLookup::answer('ns4.host.example', ['A' => ['93.184.216.4']]));
    // One that leads into a private network is never asked: it could be a neighbour of ours.
    $this->dns->onResolver('ns5.host.example', 'A', FakeDnsLookup::answer('ns5.host.example', ['A' => ['10.77.0.1', '127.0.0.1']]));
    $this->dns->onServer('93.184.216.2', 'example.com', 'A', FakeDnsLookup::answer('example.com', ['A' => ['203.0.113.9']]));
    $this->dns->onServer('93.184.216.4', 'example.com', 'A', new DnsAnswer(DnsAnswer::REFUSED));

    expect(toolPage('/en/tools/dns?name=example.com&type=A'))
        ->toContain('example.com A 93.184.216.34')
        ->toContain('They don’t all say the same.')
        ->toContain('ns1.host.example 93.184.216.1 Gives this answer')
        ->toContain('ns2.host.example 93.184.216.2 Gives another answer')
        ->toContain('ns3.host.example 93.184.216.3 Doesn’t answer')
        ->toContain('ns4.host.example 93.184.216.4 Doesn’t have the domain')
        ->toContain('ns5.host.example Has no address on the internet')
        ->and(implode(' ', $this->dns->asked))->not->toContain('@10.77.0.1')->not->toContain('@127.0.0.1');
});

it('follows an alias, tells what isn’t there from what nobody could say, and names an address', function () {
    $this->dns->onResolver('www.example.com', 'SOA', new DnsAnswer(DnsAnswer::NOERROR, false, [new DnsRecordLine('www.example.com', 'CNAME', 300, 'shop.host.example.')], [new DnsRecordLine('host.example', 'SOA', 300, 'ns1.host.example. x. 1 1 1 1 1')]));

    foreach (['93.184.216.1', '93.184.216.2'] as $server) {
        $this->dns->onServer($server, 'www.example.com', 'A', FakeDnsLookup::answer('www.example.com', ['CNAME' => ['shop.host.example.']]));
        $this->dns->onServer($server, 'example.com', 'CAA', FakeDnsLookup::answer('example.com', []));
        $this->dns->onServer($server, 'nothing.example.com', 'A', new DnsAnswer(DnsAnswer::NXDOMAIN, true));
    }

    $this->dns->onResolver('www.example.com', 'A', new DnsAnswer(DnsAnswer::NOERROR, false, [new DnsRecordLine('www.example.com', 'CNAME', 300, 'shop.host.example.'), new DnsRecordLine('shop.host.example', 'A', 60, '203.0.113.7')]));
    $this->dns->onResolver('nothing.example.com', 'SOA', new DnsAnswer(DnsAnswer::NXDOMAIN, false, [], [new DnsRecordLine('example.com', 'SOA', 300, 'x. x. 1 1 1 1 1')]));
    $this->dns->onResolver('broken.org', 'SOA', new DnsAnswer(DnsAnswer::SERVFAIL));
    $this->dns->onResolver('broken.org', 'NS', new DnsAnswer(DnsAnswer::SERVFAIL));
    $this->dns->onResolver('broken.org', 'A', new DnsAnswer(DnsAnswer::SERVFAIL));
    $this->dns->onResolver('34.216.184.93.in-addr.arpa', 'SOA', new DnsAnswer(DnsAnswer::NOERROR, false, [], [new DnsRecordLine('216.184.93.in-addr.arpa', 'SOA', 300, 'x. x. 1 1 1 1 1')]));
    $this->dns->onResolver('34.216.184.93.in-addr.arpa', 'PTR', FakeDnsLookup::answer('34.216.184.93.in-addr.arpa', ['PTR' => ['www.example.com.']]));

    expect(toolPage('/en/tools/dns?name=www.example.com&type=A'))->toContain('www.example.com CNAME shop.host.example')->toContain('shop.host.example A 203.0.113.7 1 minute')
        ->and(toolPage('/en/tools/dns?name=example.com&type=CAA'))->toContain('The name exists, but has no CAA records.')
        ->and(toolPage('/en/tools/dns?name=nothing.example.com&type=A'))->toContain('There is no such name in the DNS.')
        ->and(toolPage('/en/tools/dns?name=broken.org&type=A'))->toContain('No usable answer came back.')
        ->and(toolPage('/en/tools/dns?name=93.184.216.34'))->toContain('PTR www.example.com 1 hour')->toContain('Read from a public resolver');
});

it('checks a stranger’s DNSSEC from the registry down', function () {
    $key = FakeDnsProvider::keyFor('example.com');

    $this->dns->onResolver('nobody.com', 'SOA', new DnsAnswer(DnsAnswer::NXDOMAIN, false, [], [new DnsRecordLine('com', 'SOA', 300, 'x. x. 1 1 1 1 1')]));
    expect(toolPage('/en/tools/dnssec?name=nobody.com'))->toContain('There is no such domain in the DNS.');

    // The domain a longer name belongs to is checked.
    $this->dns->onResolver('www.example.com', 'SOA', new DnsAnswer(DnsAnswer::NOERROR, false, [], [new DnsRecordLine('example.com', 'SOA', 300, 'x. x. 1 1 1 1 1')]));
    $page = toolPage('/en/tools/dnssec?name=www.example.com');
    expect($page)->toContain('DNSSEC is on and valid')
        ->toContain('The registry hands the domain to ns1.host.example, ns2.host.example')
        ->toContain("At the registry: DS records {$key->ds->keyTag} · ECDSA P-256 (13) Belongs to a key below")
        ->toContain("On the nameservers: keys {$key->dnskey->keyTag()} · ECDSA P-256 (13) · Key that the registry vouches for");

    $this->dns->onServer('192.5.6.30', 'example.com', 'DS', FakeDnsLookup::answer('example.com', ['DS' => ['4711 13 2 '.str_repeat('ab', 32)]]));
    expect(toolPage('/en/tools/dnssec?name=example.com'))->toContain('Problem The DS record doesn’t match the zone’s key')->toContain('4711 · ECDSA P-256 (13) No such key in the zone');

    // Unsigned is no fault, and nothing learned is no answer.
    $this->dns->onServer('192.5.6.30', 'example.com', 'DS', FakeDnsLookup::answer('example.com', []));
    expect(toolPage('/en/tools/dnssec?name=example.com'))->toContain('The zone is signed, but the registry has no DS record');
    $this->dns->silence('192.5.6.30');
    expect(toolPage('/en/tools/dnssec?name=example.com'))->toContain('Not checked The registry’s nameservers didn’t answer Try again in a few minutes.')->not->toContain('checked again later');
});

it('says what is wrong with a domain whose nameservers are out of order', function () {
    $this->dns->onResolver('example.com', 'SOA', new DnsAnswer(DnsAnswer::SERVFAIL));
    $this->dns->silence('93.184.216.1')->silence('93.184.216.2');

    expect(toolPage('/en/tools/dnssec?name=example.com'))->toContain('ns1.host.example doesn’t answer at 93.184.216.1');
});

it('checks a stranger’s email records and says what they mean', function () {
    expect(toolPage('/en/tools/email?name=anna@example.com'))
        ->toContain('OK Email records are in place')
        ->toContain('Mail servers (MX) 10 mail.example.com')
        ->toContain('Who may send (SPF) v=spf1 mx -all Messages from any other server are to be refused.')
        ->toContain('What becomes of forgeries (DMARC) v=DMARC1; p=quarantine Forgeries go to spam.')
        ->toContain('selector._domainkey.example.com');

    $this->dns->onResolver('example.com', 'TXT', FakeDnsLookup::answer('example.com', ['TXT' => ['"v=spf1 +all"']]));
    $this->dns->onResolver('_dmarc.example.com', 'TXT', FakeDnsLookup::answer('_dmarc.example.com', []));
    expect(toolPage('/en/tools/email?name=example.com'))->toContain('Problem The SPF record lets anyone send')->toContain('Warning No DMARC record')->toContain('What becomes of forgeries (DMARC) None');

    $this->dns->onResolver('nobody.com', 'SOA', new DnsAnswer(DnsAnswer::NXDOMAIN, false, [], [new DnsRecordLine('com', 'SOA', 300, 'x. x. 1 1 1 1 1')]));
    expect(toolPage('/en/tools/email?name=nobody.com'))->toContain('There is no such domain in the DNS.');

    // One that takes no email, and says so.
    $this->dns->onResolver('example.com', 'MX', FakeDnsLookup::answer('example.com', ['MX' => ['0 .']]));
    expect(toolPage('/en/tools/email?name=example.com'))->toContain('Mail servers (MX) None: it says that it takes no email.');
});

it('counts what an SPF record costs its reader, with what it includes', function (string $record, ?int $count, array $missing) {
    foreach (range(1, 12) as $number) {
        $this->dns->onResolver("s{$number}.example.net", 'TXT', FakeDnsLookup::answer("s{$number}.example.net", ['TXT' => ['"v=spf1 ip4:192.0.2.1 a mx -all"']]));
    }

    $this->dns->onResolver('deep.example.net', 'TXT', FakeDnsLookup::answer('deep.example.net', ['TXT' => ['"v=spf1 include:s1.example.net redirect=s2.example.net"', '"something else"']]));
    $this->dns->onResolver('loop.example.net', 'TXT', FakeDnsLookup::answer('loop.example.net', ['TXT' => ['"v=spf1 include:loop.example.net -all"']]));
    $this->dns->onResolver('silent.example.net', 'TXT', DnsAnswer::timeout());

    $found = SpfLookups::of($record, new HealthContext(null, 'example.com', 'com', [], $this->dns, new FakeTlsProbe, microtime(true) + 60));

    expect($found?->count)->toBe($count)->and($found->missing ?? [])->toBe($missing);
})->with([
    'nothing to look up' => ['v=spf1 ip4:192.0.2.0/24 ip6:2001:db8::/32 -all', 0, []],
    'its own' => ['v=spf1 a mx:mail.example.com/24 exists:%{i}.example.com ~all', 3, []],
    'one included' => ['v=spf1 include:s1.example.net -all', 3, []],
    'included in what is included' => ['v=spf1 include:deep.example.net -all', 7, []],
    'too many' => ['v=spf1 include:s1.example.net include:s2.example.net include:s3.example.net include:s4.example.net -all', 12, []],
    'round and round' => ['v=spf1 include:loop.example.net -all', 2, []],
    'one that isn’t there' => ['v=spf1 include:gone.example.net mx -all', 2, ['gone.example.net']],
    'one that nobody answers for' => ['v=spf1 include:silent.example.net -all', null, []],
    'a redirect counts only without "all"' => ['v=spf1 redirect=s1.example.net', 3, []],
    'and not with it' => ['v=spf1 redirect=s1.example.net -all', 0, []],
]);

it('tells of an SPF record that costs too much, in the tool and in the nightly check', function () {
    foreach (['a', 'b', 'c', 'd'] as $sender) {
        $this->dns->onResolver("{$sender}.example.net", 'TXT', FakeDnsLookup::answer("{$sender}.example.net", ['TXT' => ['"v=spf1 a mx -all"']]));
    }

    $this->dns->onResolver('example.com', 'TXT', FakeDnsLookup::answer('example.com', ['TXT' => ['"v=spf1 include:a.example.net include:b.example.net include:c.example.net include:d.example.net include:gone.example.net ~all"']]));

    expect(toolPage('/en/tools/email?name=example.com'))
        ->toContain('Problem The SPF record needs too many lookups')->toContain('this one needs at least 13')
        ->toContain('Problem The SPF record includes a domain that has none')->toContain('It includes gone.example.net');
});

it('has the reader’s own browser ask the registry, and says so', function () {
    rdapList();

    $page = $this->get('/en/tools/whois?name=https://www.example.com/')->assertOk()
        ->assertSee('data-rdap="https://rdap.com-registry.example/v1/domain/example.com"', false)
        ->assertSee('Asking rdap.com-registry.example')
        ->assertSee('whois');
    // Only IANA's list was read; the registry heard nothing from us.
    Http::assertSentCount(1);
    expect($page->content())->toContain('"client transfer prohibited":"Locked')
        ->and(toolPage('/en/tools/whois'))->toContain('your own browser asks the registry, so the registry sees your internet address');

    // Names below .co.uk are in the .uk registry's record, but "not found" there can mean other things than free.
    Tld::factory()->create(['name' => 'co.uk']);
    $this->get('/en/tools/whois?name=shop.example.co.uk')->assertSee('data-rdap="https://rdap.uk-registry.example/uk/domain/example.co.uk"', false)
        ->assertSee('The registry has no record of exactly this name.')->assertDontSee('so nobody seems to have it');
    // Those below uk.com are nobody's to say.
    Tld::factory()->create(['name' => 'uk.com']);
    expect(toolPage('/en/tools/whois?name=example.uk.com'))->toContain('The registry of .uk.com has no public record that this page could read.');
    expect(toolPage('/en/tools/whois?name=example.io'))->toContain('The registry of .io has no public record that this page could read.');
});

it('asks for .fi itself, and shows no more of the holder than their name', function () {
    Http::fake([
        'data.iana.org/*' => Http::response(['services' => [[['fi'], ['https://rdap.fi/rdap/rdap/']]]]),
        'rdap.fi/rdap/rdap/domain/yritys.fi' => Http::response([
            'status' => ['active'],
            'events' => [['eventAction' => 'registration', 'eventDate' => '2017-08-15T15:02:40+03:00'], ['eventAction' => 'expiration', 'eventDate' => '2029-08-15T15:02:40+03:00']],
            'entities' => [['roles' => ['registrant'], 'vcardArray' => ['vcard', [['version', [], 'text', '4.0'], ['fn', [], 'text', 'Yritys Oy <b>'], ['adr', [], 'text', [null, null, 'Salakatu 1', 'HELSINKI', null, '00100', 'Finland']], ['email', [], 'text', 'salainen@yritys.fi']]]]],
            'nameservers' => [['ldhName' => 'NS1.Host.Example.']],
            'secureDNS' => ['delegationSigned' => true],
        ]),
        'rdap.fi/rdap/rdap/domain/vapaa.fi' => Http::response('', 404),
        'rdap.fi/*' => Http::response('Out of order', 500),
    ]);

    $page = toolPage('/en/tools/whois?name=yritys.fi');
    expect($page)->toContain('This domain is taken.')
        // The answer names no registrar, so there is no line for one.
        ->toContain('says: Holder Yritys Oy <b> Registered 15 August 2017 Expires 15 August 2029 Status active Nothing out of the ordinary. Nameservers ns1.host.example DNSSEC On')
        ->toContain('Answered by rdap.fi.')
        ->not->toContain('Salakatu')->not->toContain('salainen');
    $this->get('/en/tools/whois?name=yritys.fi')->assertSee('Yritys Oy &lt;b&gt;', false)->assertDontSee('data-rdap', false);

    expect(toolPage('/en/tools/whois?name=vapaa.fi'))->toContain('nobody seems to have it')->toContain('See whether you can register it')
        ->and(toolPage('/en/tools/whois?name=rikki.fi'))->toContain('The registry gave no usable answer.')->not->toContain('nobody seems to have it');
});

it('reads .ax from whois.ax', function () {
    fakeAxWhois(['kuuluisa.ax' => 'registered-elsewhere']);

    expect(toolPage('/sv/tools/whois?name=kuuluisa.ax'))->toContain('kuuluisa.ax')->toContain('whois.ax')
        ->and(toolPage('/en/tools/whois?name=vapaa.ax'))->toContain('nobody seems to have it');
});

it('takes only so many questions to a registry from everybody together', function () {
    config(['northname.tools.asked_by_us' => [2, 100]]);
    Http::fake(['data.iana.org/*' => Http::response(['services' => [[['fi'], ['https://rdap.fi/rdap/rdap/']]]]), 'rdap.fi/*' => Http::response('', 404)]);

    foreach (['yksi.fi' => 'nobody seems', 'kaksi.fi' => 'nobody seems', 'kolme.fi' => 'enough questions from us for the moment'] as $name => $says) {
        expect(toolPage("/en/tools/whois?name={$name}"))->toContain($says);
    }

    $this->travel(61)->seconds();
    expect(toolPage('/en/tools/whois?name=kolme.fi'))->toContain('nobody seems');
});

it('lets one visitor look up only so much in a minute and in a day', function (Tool $tool) {
    rdapList();
    config(['northname.tools.per_minute' => 3, 'northname.tools.per_day' => 5]);
    $look = fn (string $name = 'example.com') => $this->get("/en/tools/{$tool->value}?name={$name}");

    // Opening the page and typing nonsense cost nobody a question, so they don't count.
    foreach (range(1, 5) as $time) {
        $this->get("/en/tools/{$tool->value}")->assertOk();
        $look('nonsense')->assertStatus(422)->assertSee('That isn’t a domain name.');
    }

    foreach (range(1, 3) as $time) {
        $look()->assertOk();
    }

    $asked = count($this->dns->asked);
    $look()->assertStatus(429)->assertSee('That was a lot of look-ups. You can go on in 1 minute.')->assertHeader('Retry-After');
    // The other tools count together with this one, another visitor doesn't.
    $this->get('/en/tools/dns?name=example.com')->assertStatus(429);
    expect($this->dns->asked)->toHaveCount($asked);
    $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.7'])->get("/en/tools/{$tool->value}?name=example.com")->assertOk();
    $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1']);

    $this->travel(61)->seconds();
    $look()->assertOk();
    $look()->assertOk();
    $look()->assertStatus(429)->assertSee('You can go on in 1439 minutes.');
    $this->travel(1)->day();
    $look()->assertOk();
})->with(Tool::cases());

it('counts the whole network of an IPv6 visitor as one', function () {
    expect(IpAddress::subscriber('2001:db8:1:2:3:4:5:6'))->toBe(IpAddress::subscriber('2001:db8:1:2:ffff::1'))
        ->and(IpAddress::subscriber('2001:db8:1:2::1'))->not->toBe(IpAddress::subscriber('2001:db8:1:3::1'))
        ->and(IpAddress::subscriber('198.51.100.7'))->toBe('198.51.100.7');
});

it('runs only so many look-ups at the same time, and frees each place afterwards', function () {
    config(['northname.tools.at_once' => 2]);
    $taken = array_map(fn (int $place) => tap(Cache::lock("tools:place:{$place}", 60))->get(), [1, 2]);

    $this->get('/en/tools/dns?name=example.com')->assertStatus(503)->assertHeader('Retry-After', '10')->assertSee('Many people are looking something up right now.');

    $taken[0]->release();

    foreach (range(1, 3) as $time) {
        $this->get('/en/tools/dns?name=example.com')->assertOk();
    }
});

it('keeps nothing of what somebody looked up', function () {
    rdapList();
    $before = AuditLog::query()->count();

    foreach (Tool::cases() as $tool) {
        $this->get("/en/tools/{$tool->value}?name=example.com")->assertOk();
    }

    expect(AuditLog::query()->count())->toBe($before);
});

it('leads from one tool to the others with the same name, and from there to what we sell', function () {
    rdapList();
    $this->get('/en/tools/dns?name=example.com')
        ->assertSee('href="'.url('/en/tools/email').'?name=example.com"', false);
    $this->get('/en/tools/whois?name=example.com')
        ->assertSee('href="'.url('/account/watched-names').'?name=example.com"', false)
        ->assertSee('href="'.url('/en').'?q=example.com"', false);
});
