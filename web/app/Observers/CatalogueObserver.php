<?php

namespace App\Observers;

use App\Models\PromoCode;
use App\Models\User;
use App\Support\Audit;
use Illuminate\Database\Eloquent\Model;

/**
 * Every change to the catalogue (endings, wholesale costs, markup rules, promo codes) is audited, whoever makes it: the admin
 * screens, a cost sync (P21) or the seeder. Values that decide prices should never change without a trace. The nightly
 * Dynadot sync writes 21,000 costs and says what changed in one entry of its own instead (DynadotPriceSync).
 */
class CatalogueObserver
{
    public function created(Model $model): void
    {
        $this->record($model, 'created', array_keys($model->getAttributes()));
    }

    public function updated(Model $model): void
    {
        $keys = array_keys($model->getChanges());

        // A sync that finds the same price again changes nothing but the time it looked.
        if (array_diff($keys, ['synced_at', 'updated_at', 'created_at']) !== []) {
            $this->record($model, 'updated', $keys);
        }
    }

    public function deleted(Model $model): void
    {
        $this->record($model, 'deleted', []);
    }

    /**
     * @param  list<string>  $keys
     */
    private function record(Model $model, string $event, array $keys): void
    {
        $user = auth()->user();

        Audit::record('catalogue.'.class_basename($model).'_'.$event, $user instanceof User ? $user : null, [
            'id' => $model->getKey(),
            'name' => $model->getAttribute($model instanceof PromoCode ? 'code' : 'name'),
            'keys' => array_values(array_diff($keys, ['updated_at', 'created_at'])),
        ]);
    }
}
