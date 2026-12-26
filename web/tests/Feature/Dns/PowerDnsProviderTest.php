<?php

use App\Dns\Data\RecordSet;
use App\Dns\DnsError;
use App\Dns\PowerDns\PowerDnsProvider;
use App\Enums\DnsRecordType;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

// PowerDNS's API as the adapter sees it (P41), answered from a little in-memory server: zones by name, with their
// account, record sets and keys. Everything the adapter sends is recorded.

beforeEach(function () {
    config([
        'northname.dns.powerdns.url' => 'http://127.0.0.1:8081/api/v1',
        'northname.dns.powerdns.api_key' => 'test-api-key',
        'northname.dns.powerdns.account' => 'northname-testing',
    ]);

    $this->zones = [];
    $this->sent = [];
    $this->failStatus = null;

    Http::fake(function (Request $request) {
        $path = (string) preg_replace('#^http://127\.0\.0\.1:8081/api/v1/servers/localhost/#', '', urldecode(strtok($request->url(), '?') ?: ''));
        $body = $request->data();
        $this->sent[] = [$request->method(), $path, $body, $request->header('X-API-Key')[0] ?? null];

        if ($this->failStatus !== null) {
            return Http::response(['error' => 'Something broke'], $this->failStatus);
        }

        if ($path === 'zones' && $request->method() === 'POST') {
            $name = (string) $body['name'];
            $this->zones[$name] = ['name' => $name, 'account' => $body['account'], 'catalog' => $body['catalog'], 'serial' => 100, 'rrsets' => $body['rrsets'], 'keys' => []];

            return Http::response(['name' => $name], 201);
        }

        if (preg_match('#^zones/([^/]+)(/.*)?$#', $path, $found) !== 1) {
            return Http::response(['error' => 'Not found'], 404);
        }

        $name = $found[1];
        $rest = $found[2] ?? '';
        $zone = $this->zones[$name] ?? null;

        if ($zone === null) {
            return Http::response(['error' => 'Could not find domain \''.$name.'\''], 404);
        }

        return match (true) {
            $rest === '' && $request->method() === 'GET' => Http::response($zone),
            $rest === '' && $request->method() === 'PATCH' => (function () use ($name, $body) {
                foreach ($body['rrsets'] as $change) {
                    $this->zones[$name]['rrsets'] = array_values(array_filter(
                        $this->zones[$name]['rrsets'],
                        fn (array $set): bool => ! ($set['name'] === $change['name'] && $set['type'] === $change['type']),
                    ));

                    if ($change['changetype'] === 'REPLACE') {
                        unset($change['changetype']);
                        $this->zones[$name]['rrsets'][] = $change;
                    }
                }

                return Http::response(null, 204);
            })(),
            $rest === '' && $request->method() === 'DELETE' => (function () use ($name) {
                unset($this->zones[$name]);

                return Http::response(null, 204);
            })(),
            $rest === '/notify', $rest === '/rectify' => Http::response(['result' => 'ok']),
            $rest === '/cryptokeys' && $request->method() === 'GET' => Http::response($zone['keys']),
            $rest === '/cryptokeys' && $request->method() === 'POST' => (function () use ($name) {
                $this->zones[$name]['keys'][] = [
                    'id' => 7,
                    'keytype' => 'csk',
                    'active' => true,
                    'published' => true,
                    'dnskey' => '257 3 13 xVoqSDMFdJPipR08Wl3R9/8iAoaEM+CQYAVkiNEF2wLvgvwaYbsEcsjIKKowdh9Sn0yk5olTh3+EzVp31d2Z2Q==',
                    'ds' => [
                        '54669 13 1 22a19b3d37020fbf7ce84ce50f020591cceb5b49',
                        '54669 13 2 b39ff82bb5d5a9c2577b8ce323dbea2e9196dd6d1068a140e0e5b934863eff11',
                    ],
                ];

                return Http::response(end($this->zones[$name]['keys']), 201);
            })(),
            str_starts_with($rest, '/cryptokeys/') && $request->method() === 'DELETE' => (function () use ($name) {
                $this->zones[$name]['keys'] = [];

                return Http::response(null, 204);
            })(),
            default => Http::response(['error' => 'Not found'], 404),
        };
    });
});

function powerDns(): PowerDnsProvider
{
    return app(PowerDnsProvider::class);
}

it('creates a zone ns1 and ns2 pick up from the catalog, marked as this environment’s', function () {
    powerDns()->createZone('oma-nimi.com', [
        new RecordSet('@', DnsRecordType::NS, 3600, ['ns1.northname.example.', 'ns2.northname.example.']),
        new RecordSet('www', DnsRecordType::A, 300, ['192.0.2.10']),
    ]);

    [$method, $path, $body, $key] = $this->sent[1];

    expect($method)->toBe('POST')
        ->and($path)->toBe('zones')
        ->and($key)->toBe('test-api-key')
        ->and($body)->toMatchArray([
            'name' => 'oma-nimi.com.',
            'kind' => 'Master',
            'catalog' => 'catalog.northname.invalid.',
            'account' => 'northname-testing',
            'soa_edit' => 'INCEPTION-EPOCH',
            'soa_edit_api' => 'EPOCH',
            'api_rectify' => true,
            'master_tsig_key_ids' => ['northname-xfr.'],
        ])
        ->and($body['rrsets'][0]['type'])->toBe('SOA')
        ->and($body['rrsets'][0]['records'][0]['content'])->toStartWith('ns1.northname.example. hostmaster.northname.example. ')
        ->and($body['rrsets'][1])->toBe(['name' => 'oma-nimi.com.', 'type' => 'NS', 'ttl' => 3600, 'records' => [
            ['content' => 'ns1.northname.example.', 'disabled' => false],
            ['content' => 'ns2.northname.example.', 'disabled' => false],
        ]])
        ->and($body['rrsets'][2]['name'])->toBe('www.oma-nimi.com.')
        ->and(collect($this->sent)->pluck(1)->last())->toBe('zones/oma-nimi.com./notify');
});

it('changes only the record sets that differ, and removes what the app didn’t make', function () {
    powerDns()->createZone('oma-nimi.com', [
        new RecordSet('@', DnsRecordType::NS, 3600, ['ns1.northname.example.', 'ns2.northname.example.']),
        new RecordSet('www', DnsRecordType::A, 300, ['192.0.2.10']),
        new RecordSet('vanha', DnsRecordType::TXT, 300, ['"old"']),
    ]);
    // Something added by hand, of a type the app doesn't make.
    $this->zones['oma-nimi.com.']['rrsets'][] = ['name' => 'käsin.oma-nimi.com.', 'type' => 'PTR', 'ttl' => 60, 'records' => [['content' => 'x.example.net.', 'disabled' => false]]];
    $this->sent = [];

    powerDns()->replaceRecords('oma-nimi.com', [
        new RecordSet('@', DnsRecordType::NS, 3600, ['ns2.northname.example.', 'ns1.northname.example.']),
        new RecordSet('www', DnsRecordType::A, 300, ['192.0.2.20']),
    ]);

    $patch = collect($this->sent)->firstWhere(0, 'PATCH');
    $changes = collect($patch[2]['rrsets'])->map(fn (array $set): string => $set['changetype'].' '.$set['name'].' '.$set['type'])->sort()->values()->all();

    expect($changes)->toBe([
        'DELETE käsin.oma-nimi.com. PTR',
        'DELETE vanha.oma-nimi.com. TXT',
        'REPLACE www.oma-nimi.com. A',
    ])
        ->and(powerDns()->recordSets('oma-nimi.com'))->toHaveCount(2);
});

it('never touches a zone of another environment, one made by hand, or Northname’s own', function () {
    $this->zones['toinen.com.'] = ['name' => 'toinen.com.', 'account' => 'northname-production', 'catalog' => '', 'serial' => 1, 'rrsets' => [], 'keys' => []];
    $this->zones['kasin.com.'] = ['name' => 'kasin.com.', 'account' => '', 'catalog' => '', 'serial' => 1, 'rrsets' => [], 'keys' => []];

    foreach (['toinen.com' => 'northname-production', 'kasin.com' => 'nobody'] as $zone => $owner) {
        expect(fn () => powerDns()->createZone($zone, []))->toThrow(function (DnsError $error) use ($owner) {
            expect($error->errorCode)->toBe(DnsError::ZONE_TAKEN)
                ->and($error->retryable)->toBeFalse()
                ->and($error->getMessage())->toContain($owner);
        });

        expect(fn () => powerDns()->deleteZone($zone))->toThrow(DnsError::class);
    }

    foreach (['northname.example', 'www.northname.example', 'catalog.northname.invalid'] as $reserved) {
        expect(fn () => powerDns()->replaceRecords($reserved, []))->toThrow(function (DnsError $error) {
            expect($error->errorCode)->toBe(DnsError::RESERVED);
        });
    }

    expect(collect($this->sent)->whereIn(0, ['POST', 'PATCH', 'DELETE']))->toBeEmpty()
        ->and($this->zones)->toHaveKeys(['toinen.com.', 'kasin.com.']);
});

it('signs with one key, raises the serial so ns1 and ns2 fetch the signed zone, and gives the SHA-256 DS record', function () {
    powerDns()->createZone('p41-catalog-check.northname.invalid', []);
    $this->sent = [];
    $before = time();

    $key = powerDns()->sign('p41-catalog-check.northname.invalid');

    expect($key->ds->keyTag)->toBe(54669)
        ->and($key->ds->digestType)->toBe(2)
        ->and($key->ds->digest)->toBe('b39ff82bb5d5a9c2577b8ce323dbea2e9196dd6d1068a140e0e5b934863eff11')
        ->and($key->ds->key?->equals($key->dnskey))->toBeTrue();

    $sent = collect($this->sent)->map(fn (array $call): string => $call[0].' '.$call[1])->all();
    $cryptokey = collect($this->sent)->first(fn (array $call): bool => $call[0] === 'POST');
    $soa = collect($this->sent)->first(fn (array $call): bool => $call[0] === 'PATCH');

    expect($sent)->toContain('POST zones/p41-catalog-check.northname.invalid./cryptokeys', 'PUT zones/p41-catalog-check.northname.invalid./rectify')
        ->and($cryptokey[2])->toBe(['keytype' => 'csk', 'active' => true, 'published' => true, 'algorithm' => 'ECDSAP256SHA256'])
        ->and($soa[2]['rrsets'][0]['type'])->toBe('SOA')
        ->and((int) explode(' ', $soa[2]['rrsets'][0]['records'][0]['content'])[2])->toBeGreaterThanOrEqual($before);

    // Signing again leaves the key alone.
    $this->sent = [];
    powerDns()->sign('p41-catalog-check.northname.invalid');

    expect(collect($this->sent)->whereIn(0, ['POST', 'PATCH']))->toBeEmpty();

    powerDns()->unsign('p41-catalog-check.northname.invalid');

    expect($this->zones['p41-catalog-check.northname.invalid.']['keys'])->toBe([])
        ->and(collect($this->sent)->contains(fn (array $call): bool => $call[0] === 'DELETE' && $call[1] === 'zones/p41-catalog-check.northname.invalid./cryptokeys/7'))->toBeTrue();
});

it('says what went wrong without ever repeating the key', function () {
    $this->failStatus = 500;

    expect(fn () => powerDns()->hasZone('oma-nimi.com'))->toThrow(function (DnsError $error) {
        expect($error->retryable)->toBeTrue()
            ->and($error->getMessage())->toContain('500')->toContain('Something broke')
            ->not->toContain('test-api-key');
    });

    config(['northname.dns.powerdns.api_key' => null]);

    expect(fn () => powerDns()->hasZone('oma-nimi.com'))->toThrow(function (DnsError $error) {
        expect($error->errorCode)->toBe(DnsError::NOT_CONFIGURED);
    });
});

it('deletes the zone, and deleting one that isn’t there is not an error', function () {
    powerDns()->createZone('oma-nimi.com', []);

    powerDns()->deleteZone('oma-nimi.com');
    powerDns()->deleteZone('oma-nimi.com');

    expect($this->zones)->not->toHaveKey('oma-nimi.com.')
        ->and(powerDns()->hasZone('oma-nimi.com'))->toBeFalse();
});
