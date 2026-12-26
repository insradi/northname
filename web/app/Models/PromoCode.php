<?php

namespace App\Models;

use App\Enums\OrderItemStatus;
use App\Enums\PriceAction;
use App\Enums\PromoCodeState;
use App\Observers\CatalogueObserver;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Database\Factories\PromoCodeFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

/**
 * A promo code (P71): so many per cent or so much off the price of a domain, off its first year or off every year. How codes are
 * worked out together is App\Promotions\Discounts.
 *
 * A code for every year is a promise for as long as the domain stays: its renewals keep the discount. So once somebody has used a
 * code, what it gives can't be changed any more; a new code can.
 *
 * @property int $id
 * @property string $code
 * @property ?string $note
 * @property ?int $percent_bp
 * @property ?int $amount_cents
 * @property bool $every_year
 * @property list<string> $actions
 * @property ?list<string> $endings
 * @property ?Carbon $starts_at
 * @property ?Carbon $ends_at
 * @property ?int $most_uses
 * @property ?int $most_uses_each
 * @property bool $combines
 * @property bool $is_active
 */
#[ObservedBy(CatalogueObserver::class)]
#[Fillable([
    'code', 'note', 'percent_bp', 'amount_cents', 'every_year', 'actions', 'endings', 'starts_at', 'ends_at', 'most_uses', 'most_uses_each',
    'combines', 'is_active',
])]
class PromoCode extends Model
{
    /** @use HasFactory<PromoCodeFactory> */
    use HasFactory;

    /** What a code can be for. A restore costs what the registry charges for a mistake, so nothing is taken off that. */
    public const ACTIONS = [PriceAction::Register, PriceAction::Transfer, PriceAction::Renew];

    /** What stays as it is once the code has been used. */
    public const PROMISED = ['code', 'percent_bp', 'amount_cents', 'every_year', 'combines'];

    protected static function booted(): void
    {
        static::updating(function (PromoCode $code): void {
            if ($code->isDirty(self::PROMISED) && $code->isUsed()) {
                throw new LogicException("{$code->getOriginal('code')} has been used, so what it gives can’t change any more.");
            }
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'percent_bp' => 'integer',
            'amount_cents' => 'integer',
            'every_year' => 'boolean',
            'actions' => 'array',
            'endings' => 'array',
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'most_uses' => 'integer',
            'most_uses_each' => 'integer',
            'combines' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    /**
     * As codes are kept: people type them in small letters and with spaces.
     */
    public static function tidy(string $typed): string
    {
        return mb_strtoupper((string) preg_replace('/\s+/u', '', $typed));
    }

    /**
     * Whether it can be typed for this kind of order and this ending.
     */
    public function covers(string $ending, PriceAction $action): bool
    {
        return in_array($action->value, $this->actions, true)
            && ($this->endings === null || $this->endings === [] || in_array($ending, $this->endings, true));
    }

    /**
     * What it takes off a domain ordered for so many years.
     *
     * @param  int  $priceCents  The price of the whole period
     * @param  int  $yearCents  The price of one year
     */
    public function offCents(int $priceCents, int $yearCents, int $years): int
    {
        $base = $this->every_year ? $priceCents : min($yearCents, $priceCents);
        $off = $this->percent_bp === null
            ? (int) $this->amount_cents * ($this->every_year ? max(1, $years) : 1)
            : intdiv($base * $this->percent_bp + 5000, 10000);

        return min($off, $base);
    }

    /**
     * How many domains it has been used for, leaving out those that came to nothing: a customer whose order failed or ran out
     * may use the code again.
     */
    public function uses(?Account $account = null): int
    {
        return $this->discounts()
            ->where('is_kept', false)
            ->whereHas('orderItem', fn ($item) => $item
                ->whereNotIn('status', [OrderItemStatus::Failed->value, OrderItemStatus::Refunded->value, OrderItemStatus::Cancelled->value])
                ->when($account !== null, fn ($own) => $own->whereHas('order', fn ($order) => $order->where('account_id', $account?->id))))
            ->count();
    }

    /**
     * How many more domains it can be used for, by this account if one is given. Null when there is no limit.
     */
    public function left(?Account $account = null): ?int
    {
        $left = array_filter([
            $this->most_uses === null ? null : $this->most_uses - $this->uses(),
            $this->most_uses_each === null || $account === null ? null : $this->most_uses_each - $this->uses($account),
        ], is_int(...));

        return $left === [] ? null : max(0, min($left));
    }

    public function state(?CarbonInterface $now = null): PromoCodeState
    {
        $now ??= now();

        return match (true) {
            ! $this->is_active => PromoCodeState::Off,
            $this->ends_at !== null && $this->ends_at->lessThanOrEqualTo($now) => PromoCodeState::Ended,
            $this->starts_at !== null && $this->starts_at->greaterThan($now) => PromoCodeState::NotYet,
            $this->most_uses !== null && $this->left() === 0 => PromoCodeState::UsedUp,
            default => PromoCodeState::Open,
        };
    }

    /**
     * Whether an order has it, whatever became of the order, or a domain keeps it.
     */
    public function isUsed(): bool
    {
        return $this->discounts()->exists() || $this->domains()->exists();
    }

    /**
     * @return HasMany<OrderItemDiscount, $this>
     */
    public function discounts(): HasMany
    {
        return $this->hasMany(OrderItemDiscount::class);
    }

    /**
     * Domains whose renewals keep the discount.
     *
     * @return BelongsToMany<Domain, $this>
     */
    public function domains(): BelongsToMany
    {
        return $this->belongsToMany(Domain::class, 'domain_promo_codes');
    }
}
