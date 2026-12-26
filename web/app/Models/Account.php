<?php

namespace App\Models;

use App\Enums\AccountRole;
use Carbon\Carbon;
use Database\Factories\AccountFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A customer account: owns domains, contacts, orders, invoices and credit. Users join it with a role.
 *
 * @property ?Carbon $closed_at Its last member closed their account (P57)
 * @property ?Carbon $anonymised_at
 */
#[Fillable(['name', 'vat_id', 'einvoice_address', 'einvoice_operator', 'frozen_at', 'frozen_reason', 'change_delay', 'closed_at', 'anonymised_at'])]
class Account extends Model
{
    /** @use HasFactory<AccountFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'frozen_at' => 'datetime',
            'change_delay' => 'boolean',
            'closed_at' => 'datetime',
            'anonymised_at' => 'datetime',
        ];
    }

    /**
     * Sensitive changes wait for the owners (P49): see App\Security\ChangeDelay.
     */
    public function delaysChanges(): bool
    {
        return (bool) $this->getAttribute('change_delay');
    }

    /**
     * @return HasMany<DelayedChange, $this>
     */
    public function delayedChanges(): HasMany
    {
        return $this->hasMany(DelayedChange::class);
    }

    /**
     * Frozen after a chargeback (P32): its domains are locked at the registry and can't be unlocked or moved away
     * until staff lift the freeze.
     */
    public function isFrozen(): bool
    {
        return $this->getAttribute('frozen_at') !== null;
    }

    /**
     * @return BelongsToMany<User, $this, AccountMembership>
     */
    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class)
            ->using(AccountMembership::class)
            ->withPivot('role')
            ->withTimestamps();
    }

    /**
     * The members who can pay: owners and billing members (renewals, credit, invoices).
     *
     * @return Collection<int, User>
     */
    public function payers(): Collection
    {
        return $this->users()
            ->wherePivotIn('role', [AccountRole::Owner->value, AccountRole::Billing->value])
            ->orderBy('users.id')
            ->get();
    }

    /**
     * The first owner: who hears about an order nobody placed, such as an automatic renewal (P42).
     */
    public function firstOwner(): ?User
    {
        return $this->users()->wherePivot('role', AccountRole::Owner->value)->orderBy('users.id')->first();
    }

    /**
     * @return HasMany<Contact, $this>
     */
    public function contacts(): HasMany
    {
        return $this->hasMany(Contact::class);
    }

    /**
     * @return HasMany<Domain, $this>
     */
    public function domains(): HasMany
    {
        return $this->hasMany(Domain::class);
    }

    /**
     * Names somebody else has, which the account has us watch (P65).
     *
     * @return HasMany<NameWatch, $this>
     */
    public function nameWatches(): HasMany
    {
        return $this->hasMany(NameWatch::class);
    }

    /**
     * Tokens of the customer API that work in it (P74).
     *
     * @return HasMany<ApiToken, $this>
     */
    public function apiTokens(): HasMany
    {
        return $this->hasMany(ApiToken::class);
    }

    /**
     * Where it has us tell what happens in it (P74).
     *
     * @return HasMany<WebhookEndpoint, $this>
     */
    public function webhooks(): HasMany
    {
        return $this->hasMany(WebhookEndpoint::class);
    }

    /**
     * The yearly "confirm your details" requests (P53).
     *
     * @return HasMany<DataConfirmation, $this>
     */
    public function dataConfirmations(): HasMany
    {
        return $this->hasMany(DataConfirmation::class);
    }

    /**
     * @return HasMany<Order, $this>
     */
    public function orders(): HasMany
    {
        return $this->hasMany(Order::class);
    }

    /**
     * @return HasMany<Payment, $this>
     */
    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    /**
     * @return HasMany<Invoice, $this>
     */
    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class);
    }

    /**
     * @return HasMany<LedgerEntry, $this>
     */
    public function ledgerEntries(): HasMany
    {
        return $this->hasMany(LedgerEntry::class);
    }

    /**
     * Current account credit in cents: the running balance of the newest ledger entry.
     */
    public function creditBalanceCents(): int
    {
        return (int) ($this->ledgerEntries()->latest('id')->value('balance_after_cents') ?? 0);
    }
}
