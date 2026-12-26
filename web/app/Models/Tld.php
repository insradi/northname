<?php

namespace App\Models;

use App\Enums\RegistryBackend;
use App\Observers\CatalogueObserver;
use App\Support\Localization\LocaleFormat;
use Database\Factories\TldFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property RegistryBackend $backend
 * @property string $name
 * @property bool $is_active We sell it: its names are renewed and moved here, and new ones ordered while there are any
 * @property bool $new_registrations Its registry gives out new names (P73). OVH has stopped with .ovh, and goes on renewing those there are
 * @property bool $supports_idn
 * @property ?string $idn_characters
 * @property ?bool $supports_privacy The holder can be kept out of the public record (P67); null where there is nothing to switch, or nobody has said
 */
#[ObservedBy(CatalogueObserver::class)]
#[Fillable(['name', 'backend', 'is_active', 'new_registrations', 'supports_idn', 'idn_characters', 'allowed_years', 'grace_period_days', 'redemption_period_days', 'supports_dnssec', 'supports_privacy'])]
class Tld extends Model
{
    /** @use HasFactory<TldFactory> */
    use HasFactory;

    /**
     * What an ending has to be for somebody to order a new name under it: for `where()`. Everything about new names asks for this;
     * renewals, transfers and prices go by `is_active` alone.
     */
    public const OPEN = ['is_active' => true, 'new_registrations' => true];

    /** @var array<string, mixed> */
    protected $attributes = ['new_registrations' => true];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'backend' => RegistryBackend::class,
            'is_active' => 'boolean',
            'new_registrations' => 'boolean',
            'supports_idn' => 'boolean',
            'supports_dnssec' => 'boolean',
            'supports_privacy' => 'boolean',
            'allowed_years' => 'array',
        ];
    }

    /**
     * Whether somebody can order a new name under it (see OPEN).
     */
    public function isOpen(): bool
    {
        return $this->is_active && $this->new_registrations;
    }

    /**
     * Whether this ending gives out a name, written as it goes to the registry: one label in front of the ending. A price belongs to
     * an ending, so nothing is ordered at it that isn't one of its names (P51).
     */
    public function gives(string $domain): bool
    {
        return LocaleFormat::domainToAscii($domain) === $domain && explode('.', $domain, 2)[1] === $this->name;
    }

    /**
     * @return HasMany<TldCost, $this>
     */
    public function costs(): HasMany
    {
        return $this->hasMany(TldCost::class);
    }

    /**
     * @return HasMany<PriceRule, $this>
     */
    public function priceRules(): HasMany
    {
        return $this->hasMany(PriceRule::class);
    }

    /**
     * @return HasMany<Domain, $this>
     */
    public function domains(): HasMany
    {
        return $this->hasMany(Domain::class);
    }
}
