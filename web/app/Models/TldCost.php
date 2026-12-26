<?php

namespace App\Models;

use App\Enums\CostSource;
use App\Enums\PriceAction;
use App\Observers\CatalogueObserver;
use Database\Factories\TldCostFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property PriceAction $action
 * @property int $years
 * @property int $cost_cents
 * @property string $currency
 */
#[ObservedBy(CatalogueObserver::class)]
#[Fillable(['tld_id', 'action', 'years', 'cost_cents', 'currency', 'source', 'synced_at'])]
class TldCost extends Model
{
    /** @use HasFactory<TldCostFactory> */
    use HasFactory;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'action' => PriceAction::class,
            'source' => CostSource::class,
            'years' => 'integer',
            'cost_cents' => 'integer',
            'synced_at' => 'datetime',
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
