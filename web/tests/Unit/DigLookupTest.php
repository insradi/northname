<?php

use App\Enums\DnssecValidation;
use App\Health\Dns\DigLookup;
use App\Health\Dns\DnsAnswer;

// dig and delv as they print on server (BIND 9.20.29, captured 2026-09-28 for P64).

it('reads an authoritative answer', function () {
    $answer = DigLookup::parse(<<<'OUT'
;; Got answer:
;; ->>HEADER<<- opcode: QUERY, status: NOERROR, id: 34298
;; flags: qr aa; QUERY: 1, ANSWER: 2, AUTHORITY: 0, ADDITIONAL: 5

;; OPT PSEUDOSECTION:
; EDNS: version: 0, flags:; udp: 1232
;; ANSWER SECTION:
northname.example.		3600	IN	NS	ns1.northname.example.
northname.example.		3600	IN	NS	ns2.northname.example.

;; ADDITIONAL SECTION:
ns2.northname.example.	3600	IN	A	192.0.34.126
ns1.northname.example.	3600	IN	A	192.0.34.125
ns2.northname.example.	3600	IN	AAAA	2620:0:2d0:126::1
ns1.northname.example.	3600	IN	AAAA	2620:0:2d0:125::1

OUT, 0);

    expect($answer->status)->toBe(DnsAnswer::NOERROR)
        ->and($answer->authoritative)->toBeTrue()
        ->and($answer->data('NS', 'northname.example'))->toBe(['ns1.northname.example.', 'ns2.northname.example.'])
        ->and($answer->data('AAAA', 'ns1.northname.example', 'additional'))->toBe(['2620:0:2d0:125::1']);
});

it('reads a referral from the parent zone', function () {
    $answer = DigLookup::parse(<<<'OUT'
;; Got answer:
;; ->>HEADER<<- opcode: QUERY, status: NOERROR, id: 28529
;; flags: qr; QUERY: 1, ANSWER: 0, AUTHORITY: 2, ADDITIONAL: 5

;; OPT PSEUDOSECTION:
; EDNS: version: 0, flags:; udp: 1452
;; AUTHORITY SECTION:
northname.example.		21600	IN	NS	ns1.northname.example.
northname.example.		21600	IN	NS	ns2.northname.example.

;; ADDITIONAL SECTION:
ns1.northname.example.	21600	IN	A	192.0.34.125
ns1.northname.example.	21600	IN	AAAA	2620:0:2d0:125::1
ns2.northname.example.	21600	IN	A	192.0.34.126
ns2.northname.example.	21600	IN	AAAA	2620:0:2d0:126::1

OUT, 0);

    expect($answer->authoritative)->toBeFalse()
        ->and($answer->answer)->toBe([])
        ->and($answer->data('NS', 'northname.example', 'authority'))->toBe(['ns1.northname.example.', 'ns2.northname.example.'])
        ->and(count($answer->additional))->toBe(4);
});

it('keeps a DS digest split over two fields, and reads refusals, missing names and silence', function () {
    $ds = DigLookup::parse(<<<'OUT'
;; ->>HEADER<<- opcode: QUERY, status: NOERROR, id: 8360
;; flags: qr aa; QUERY: 1, ANSWER: 1, AUTHORITY: 0, ADDITIONAL: 1

;; ANSWER SECTION:
northname.example.		900	IN	DS	55648 13 2 B4C8C1FE2E7477127B27115656AD6256F424625BF5C1E2770CE6D6E3 7DF61D17
OUT, 0);

    expect($ds->data('DS', 'northname.example'))->toBe(['55648 13 2 B4C8C1FE2E7477127B27115656AD6256F424625BF5C1E2770CE6D6E3 7DF61D17']);

    expect(DigLookup::parse(<<<'OUT'
;; Got answer:
;; ->>HEADER<<- opcode: QUERY, status: REFUSED, id: 44384
;; flags: qr; QUERY: 1, ANSWER: 0, AUTHORITY: 0, ADDITIONAL: 1
OUT, 0))
        ->status->toBe(DnsAnswer::REFUSED)
        ->authoritative->toBeFalse();

    $missing = DigLookup::parse(<<<'OUT'
;; ->>HEADER<<- opcode: QUERY, status: NXDOMAIN, id: 47300
;; flags: qr aa; QUERY: 1, ANSWER: 0, AUTHORITY: 1, ADDITIONAL: 1

;; AUTHORITY SECTION:
fi.			86400	IN	SOA	a.fi. fi-domain-tech.ficora.fi. 2026092868 3605 1800 2419200 86400
OUT, 0);

    expect($missing->status)->toBe(DnsAnswer::NXDOMAIN)
        ->and($missing->data('SOA', 'fi', 'authority'))->toHaveCount(1);

    $silent = DigLookup::parse(";; communications error to 192.0.2.1#53: timed out\n;; no servers could be reached\n", 9);

    expect($silent->status)->toBe(DnsAnswer::TIMEOUT)
        ->and($silent->reached())->toBeFalse();
});

it('reads what delv says about DNSSEC', function (string $output, ?DnssecValidation $validation) {
    expect(DigLookup::validationOf($output))->toBe($validation);
})->with([
    'secure' => ["; fully validated\nnorthname.example.\t\t300\tIN\tA\t192.0.34.96\n", DnssecValidation::Secure],
    'unsigned' => ["; unsigned answer\nesimerkki.ovh.\t\t1422\tIN\tA\t192.0.2.208\n", DnssecValidation::Insecure],
    'secure nxdomain' => ["; negative response, fully validated\n; x.fi.\t1800 IN\t\\-ANY ;-\$NXDOMAIN\n\n;; resolution failed: ncache nxdomain\n", DnssecValidation::Secure],
    'bogus (to be confirmed)' => ["\n;; resolution failed: failure\n", null],
    'no answer' => ["\n;; resolution failed: timed out\n", DnssecValidation::Unknown],
]);

it('tells a bogus domain from one that doesn’t resolve at all', function () {
    expect(DigLookup::resolvesWithoutValidation("; answer not validated\ndnssec-failed.org.\t300\tIN\tA\t96.99.227.255\n"))->toBeTrue()
        ->and(DigLookup::resolvesWithoutValidation("\n;; resolution failed: SERVFAIL\n"))->toBeFalse();
});
