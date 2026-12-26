<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * One yearly "confirm your details" request to an account (P53), kept with what it showed, for audits (ICANN's WDRP
 * asks registrars to keep the date, time and content of every notice).
 *
 * @property string $uuid
 * @property Carbon $sent_at
 * @property ?Carbon $confirmed_at
 * @property list<int> $contact_ids
 * @property list<array<string, mixed>> $shown
 */
#[Fillable(['account_id', 'sent_at', 'recipients', 'contact_ids', 'shown', 'confirmed_at', 'confirmed_by', 'confirmed_email'])]
class DataConfirmation extends Model
{
    protected static function booted(): void
    {
        static::creating(function (DataConfirmation $confirmation): void {
            $confirmation->uuid = (string) Str::uuid();
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'sent_at' => 'datetime',
            'recipients' => 'integer',
            'confirmed_at' => 'datetime',
            'contact_ids' => 'array',
            'shown' => 'array',
        ];
    }

    /**
     * @return BelongsTo<Account, $this>
     */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }
}
