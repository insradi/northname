<?php

use App\Checkout\FinnishIds;

it('recognises valid Finnish personal identity codes', function (string $code, bool $valid) {
    expect(FinnishIds::isPersonalIdentityCode($code))->toBe($valid);
})->with([
    'Traficom’s own example' => ['031294-311W', true],
    'lower-case check character' => ['031294-311w', true],
    '2000s with A' => ['010101A123N', true],
    'wrong check character' => ['031294-311X', false],
    'impossible date' => ['310299-123A', false],
    'wrong format' => ['0312943-11W', false],
    'in the future' => ['010199A1234', false],
]);

it('recognises valid Finnish business IDs', function (string $id, bool $valid) {
    expect(FinnishIds::isBusinessId($id))->toBe($valid);
})->with([
    'Traficom’s own example' => ['2834721-7', true],
    'wrong check digit' => ['2834721-8', false],
    'missing hyphen' => ['28347217', false],
    'too short' => ['283472-7', false],
]);
