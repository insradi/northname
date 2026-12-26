<?php

namespace App\Models;

use App\Enums\ContactType;
use Database\Factories\ContactFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * @property ContactType $type
 * @property bool $came_with_domain The holder of a domain moved here from another account (P66): never offered for others
 */
#[Fillable([
    'account_id', 'type', 'first_name', 'last_name', 'organization', 'registration_number', 'vat_number',
    'email', 'phone', 'address_line1', 'address_line2', 'city', 'postal_code', 'state', 'country_code',
    'registry_data', 'is_default', 'email_verified_at', 'details_confirmed_at', 'came_with_domain',
])]
#[Hidden(['registry_data'])]
class Contact extends Model
{
    /** @use HasFactory<ContactFactory> */
    use HasFactory, SoftDeletes;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'type' => ContactType::class,
            'registry_data' => 'encrypted:array',
            'is_default' => 'boolean',
            'email_verified_at' => 'datetime',
            'details_confirmed_at' => 'datetime',
            'came_with_domain' => 'boolean',
        ];
    }

    /** As the database has it for a new row. */
    protected $attributes = ['came_with_domain' => false];

    /**
     * Those an account may choose for new domains: its own, not the holders of domains that were moved to it.
     *
     * @param  Builder<Contact>  $query
     */
    public function scopeOwn(Builder $query): void
    {
        $query->where('came_with_domain', false);
    }

    /**
     * @return BelongsTo<Account, $this>
     */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    /**
     * @return HasMany<ContactRegistryHandle, $this>
     */
    public function registryHandles(): HasMany
    {
        return $this->hasMany(ContactRegistryHandle::class);
    }

    public function displayName(): string
    {
        return $this->organization ?? trim($this->first_name.' '.$this->last_name);
    }
}
