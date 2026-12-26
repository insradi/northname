<?php

namespace App\Models;

use App\Enums\DomainStatus;
use App\Observers\DomainObserver;
use Carbon\Carbon;
use Database\Factories\DomainFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * @property DomainStatus $status
 * @property ?Carbon $suspended_at On hold because of an abuse report (P48)
 * @property ?Carbon $left_at When it moved away, was deleted or turned out never to be registered (P57)
 * @property ?bool $whois_privacy The public record hides the holder, as the registrar has confirmed (P67); null when it is not known
 * @property bool $parked_page Visitors see a page of ours while the domain has no website (P61)
 * @property bool $for_sale That page says the domain is for sale
 */
#[Fillable([
    'account_id', 'tld_id', 'name', 'unicode_name', 'status', 'registry_id', 'registered_at', 'expires_at',
    'auto_renew', 'transfer_lock', 'whois_privacy', 'auth_code', 'last_synced_at', 'suspended_at', 'suspension_report_id',
    'parked_page', 'for_sale',
])]
#[Hidden(['auth_code'])]
#[ObservedBy(DomainObserver::class)]
class Domain extends Model
{
    /** @use HasFactory<DomainFactory> */
    use HasFactory;

    /** As the database has it for a new row. */
    protected $attributes = ['parked_page' => true, 'for_sale' => false];

    /** No longer with Northname: moved to another registrar, deleted by the registry, or never registered. */
    public const GONE = [DomainStatus::TransferredOut, DomainStatus::Deleted, DomainStatus::Failed];

    protected static function booted(): void
    {
        // When it left starts the clock on what is kept for it (P57); a domain that comes back hasn't left.
        static::saving(function (Domain $domain): void {
            if ($domain->isDirty('status')) {
                $domain->setAttribute('left_at', in_array($domain->status, self::GONE, true) ? ($domain->left_at ?? now()) : null);
            }
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'status' => DomainStatus::class,
            'registered_at' => 'datetime',
            'expires_at' => 'datetime',
            'last_synced_at' => 'datetime',
            'auto_renew' => 'boolean',
            'transfer_lock' => 'boolean',
            'whois_privacy' => 'boolean',
            'parked_page' => 'boolean',
            'for_sale' => 'boolean',
            'auth_code' => 'encrypted',
            'suspended_at' => 'datetime',
            'left_at' => 'datetime',
        ];
    }

    /**
     * The abuse report the domain is suspended for (P48).
     *
     * @return BelongsTo<AbuseReport, $this>
     */
    public function suspensionReport(): BelongsTo
    {
        return $this->belongsTo(AbuseReport::class, 'suspension_report_id');
    }

    public function isSuspended(): bool
    {
        return $this->suspended_at !== null;
    }

    /**
     * @return BelongsTo<Account, $this>
     */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    /**
     * @return BelongsTo<Tld, $this>
     */
    public function tld(): BelongsTo
    {
        return $this->belongsTo(Tld::class);
    }

    /**
     * @return BelongsToMany<Contact, $this, DomainContact>
     */
    public function contacts(): BelongsToMany
    {
        return $this->belongsToMany(Contact::class, 'domain_contacts')
            ->using(DomainContact::class)
            ->withPivot('role')
            ->withTimestamps();
    }

    /**
     * @return HasMany<DomainNameserver, $this>
     */
    public function nameservers(): HasMany
    {
        return $this->hasMany(DomainNameserver::class)->orderBy('position');
    }

    /**
     * @return HasMany<DomainDsRecord, $this>
     */
    public function dsRecords(): HasMany
    {
        return $this->hasMany(DomainDsRecord::class);
    }

    /**
     * @return HasMany<RegistryOperation, $this>
     */
    public function registryOperations(): HasMany
    {
        return $this->hasMany(RegistryOperation::class);
    }

    /**
     * @return HasOne<DnsZone, $this>
     */
    public function dnsZone(): HasOne
    {
        return $this->hasOne(DnsZone::class);
    }

    /**
     * Its names whose visitors are sent to another address (P61).
     *
     * @return HasMany<WebForward, $this>
     */
    public function webForwards(): HasMany
    {
        return $this->hasMany(WebForward::class)->orderBy('host');
    }

    /**
     * Its addresses that are forwarded to mailboxes elsewhere (P62).
     *
     * @return HasMany<MailAlias, $this>
     */
    public function mailAliases(): HasMany
    {
        return $this->hasMany(MailAlias::class)->orderBy('local_part');
    }

    /**
     * The latest health check (P64).
     *
     * @return HasOne<DomainHealthCheck, $this>
     */
    public function healthCheck(): HasOne
    {
        return $this->hasOne(DomainHealthCheck::class);
    }

    /**
     * Requests to move the domain to another registrar (P49).
     *
     * @return HasMany<TransferAwayRequest, $this>
     */
    public function transferAwayRequests(): HasMany
    {
        return $this->hasMany(TransferAwayRequest::class);
    }

    /**
     * @return HasMany<DelayedChange, $this>
     */
    public function delayedChanges(): HasMany
    {
        return $this->hasMany(DelayedChange::class);
    }

    /**
     * Codes it was ordered with that take something off every renewal (P71).
     *
     * @return BelongsToMany<PromoCode, $this>
     */
    public function promoCodes(): BelongsToMany
    {
        return $this->belongsToMany(PromoCode::class, 'domain_promo_codes')->orderBy('promo_codes.id');
    }

    /**
     * Reminders and notices sent about its expiry (P42).
     *
     * @return HasMany<DomainNotice, $this>
     */
    public function notices(): HasMany
    {
        return $this->hasMany(DomainNotice::class);
    }
}
