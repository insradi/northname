<?php

namespace App\Payments\Bank;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * For a form that takes an account number.
 */
final class ValidIban implements ValidationRule
{
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! is_string($value) || ! Iban::isValid($value)) {
            $fail('The check digits don’t match. Compare it with the number your bank gives.');
        }
    }
}
