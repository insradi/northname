<?php

use App\Registry\Data\DnskeyData;
use App\Registry\Data\DsData;

// Known answers: the example in RFC 6605 (section 6.1), and a throwaway zone that PowerDNS signed, with the DS records it
// listed for it.

it('works out the key tag and DS record registries publish', function (string $owner, string $dnskey, int $keyTag, int $digestType, string $digest) {
    $key = DnskeyData::fromPresentation($dnskey);

    expect($key)->not->toBeNull()
        ->and($key?->keyTag())->toBe($keyTag)
        ->and($key?->ds($owner, $digestType)->toArray())->toBe([
            'key_tag' => $keyTag,
            'algorithm' => 13,
            'digest_type' => $digestType,
            'digest' => $digest,
        ]);
})->with([
    'RFC 6605, SHA-256' => [
        'example.net',
        '257 3 13 GojIhhXUN/u4v54ZQqGSnyhWJwaubCvTmeexv7bR6edbkrSqQpF64cYbcB7wNcP+e+MAnLr+Wi9xMWyQLc8NAA==',
        55648,
        2,
        'b4c8c1fe2e7477127b27115656ad6256f424625bf5c1e2770ce6d6e37df61d17',
    ],
    'PowerDNS, SHA-256' => [
        'p41-catalog-check.northname.invalid.',
        '257 3 13 xVoqSDMFdJPipR08Wl3R9/8iAoaEM+CQYAVkiNEF2wLvgvwaYbsEcsjIKKowdh9Sn0yk5olTh3+EzVp31d2Z2Q==',
        54669,
        2,
        'b39ff82bb5d5a9c2577b8ce323dbea2e9196dd6d1068a140e0e5b934863eff11',
    ],
    'PowerDNS, SHA-384' => [
        'P41-Catalog-Check.northname.invalid',
        '257 3 13 xVoqSDMFdJPipR08Wl3R9/8iAoaEM+CQYAVkiNEF2wLvgvwaYbsEcsjIKKowdh9Sn0yk5olTh3+EzVp31d2Z2Q==',
        54669,
        4,
        '0ee0d80d13b1d0376bd976ce4fa5fa0a52980f99942310008725fe10c2eac3ed6e6d22be132ec5469c976e452f320db6',
    ],
]);

it('reads keys as dig and PowerDNS print them, split or not, and nothing else', function () {
    $split = DnskeyData::fromPresentation('257 3 13 GojIhhXUN/u4v54ZQqGSnyhWJwaubCvTmeexv7bR6edbkrSqQpF64cYb cB7wNcP+e+MAnLr+Wi9xMWyQLc8NAA==');

    expect($split?->publicKey)->toBe('GojIhhXUN/u4v54ZQqGSnyhWJwaubCvTmeexv7bR6edbkrSqQpF64cYbcB7wNcP+e+MAnLr+Wi9xMWyQLc8NAA==')
        ->and($split?->presentation())->toBe('257 3 13 GojIhhXUN/u4v54ZQqGSnyhWJwaubCvTmeexv7bR6edbkrSqQpF64cYbcB7wNcP+e+MAnLr+Wi9xMWyQLc8NAA==')
        ->and(DnskeyData::fromPresentation('257 3 13'))->toBeNull()
        ->and(DnskeyData::fromPresentation('SOA something else'))->toBeNull()
        ->and(DnskeyData::fromPresentation('257 3 13 not*base64'))->toBeNull();
});

it('carries its key beside a DS record without changing what the DS record is', function () {
    $key = DnskeyData::fromPresentation('257 3 13 GojIhhXUN/u4v54ZQqGSnyhWJwaubCvTmeexv7bR6edbkrSqQpF64cYbcB7wNcP+e+MAnLr+Wi9xMWyQLc8NAA==');
    $ds = $key?->ds('example.net');
    $bare = new DsData(55648, 13, 2, 'B4C8C1FE2E7477127B27115656AD6256F424625BF5C1E2770CE6D6E37DF61D17');

    expect($ds?->equals($bare))->toBeTrue()
        ->and($ds?->toArray())->toBe($bare->toArray())
        ->and($ds?->toRequest())->toBe(['ds' => $bare->toArray(), 'dnskey' => $key?->toArray()])
        ->and($bare->toRequest())->toBe(['ds' => $bare->toArray()])
        ->and(DsData::fromMixed($ds?->toArray(), $key?->toArray())->key?->equals($key))->toBeTrue();
});
