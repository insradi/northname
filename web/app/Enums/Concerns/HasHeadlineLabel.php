<?php

namespace App\Enums\Concerns;

use Illuminate\Support\Str;

/**
 * Human-readable, translatable label from the case name (PendingPayment → "Pending payment").
 */
trait HasHeadlineLabel
{
    public function getLabel(): string
    {
        return __(Str::ucfirst(Str::lower(Str::headline($this->name))));
    }
}
