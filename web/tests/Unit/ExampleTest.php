<?php

use Brick\Money\Money;

it('keeps money in minor units', function () {
    $price = Money::ofMinor(1234, 'EUR');

    expect((string) $price->getAmount())->toBe('12.34')
        ->and($price->getMinorAmount()->toInt())->toBe(1234);
});
