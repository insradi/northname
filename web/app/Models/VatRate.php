<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['country_code', 'rate_bp', 'type', 'valid_from', 'valid_to'])]
class VatRate extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'rate_bp' => 'integer',
            'valid_from' => 'date',
            'valid_to' => 'date',
        ];
    }
}
