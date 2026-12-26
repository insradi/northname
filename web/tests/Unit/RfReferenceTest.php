<?php

use App\Payments\RfReference;

it('builds Finnish national references with the 7-3-1 check digit', function (string $base, string $reference) {
    expect(RfReference::national($base))->toBe($reference);
})->with([
    ['123', '1232'],
    ['100000', '1000009'],
]);

it('builds RF references that validate', function () {
    expect(RfReference::forNumber(123))->toBe('RF111232')
        ->and(RfReference::forNumber(100000))->toBe('RF021000009');

    foreach ([100, 100001, 123456789, 9999999999] as $base) {
        expect(RfReference::isValid(RfReference::forNumber($base)))->toBeTrue();
    }
});

it('checks references the way banks print them', function (string $reference, bool $valid) {
    expect(RfReference::isValid($reference))->toBe($valid);
})->with([
    'ISO 11649 example' => ['RF18 5390 0754 7034', true],
    'lower case' => ['rf18539007547034', true],
    'wrong check digits' => ['RF19 5390 0754 7034', false],
    'not RF' => ['FI18 5390 0754 7034', false],
]);

it('formats references in groups of four', function () {
    expect(RfReference::format('RF021000009'))->toBe('RF02 1000 009');
});
