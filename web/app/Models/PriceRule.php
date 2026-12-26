<?php

namespace App\Models;

use App\Enums\PriceAction;
use App\Enums\RoundingMode;
use App\Observers\CatalogueObserver;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Markup applied on top of the wholesale cost. A rule with no TLD and no action is the default.
 *
 * @property ?PriceAction $action
 * @property RoundingMode $rounding
 * @property int $markup_percent_bp
 * @property int $markup_fixed_cents
 * @property int $minimum_margin_cents
 * @property int $priority
 * @property bool $is_active
 */
#[ObservedBy(CatalogueObserver::class)]
#[Fillable(['tld_id', 'action', 'markup_percent_bp', 'markup_fixed_cents', 'minimum_margin_cents', 'rounding', 'priority', 'is_active'])]
class PriceRule extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'action' => PriceAction::class,
            'rounding' => RoundingMode::class,
            'markup_percent_bp' => 'integer',
            'markup_fixed_cents' => 'integer',
            'minimum_margin_cents' => 'integer',
            'priority' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    /**
     * @return BelongsTo<Tld, $this>
     */
    public function tld(): BelongsTo
    {
        return $this->belongsTo(Tld::class);
    }
}
