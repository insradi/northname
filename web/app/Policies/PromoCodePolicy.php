<?php

namespace App\Policies;

use App\Enums\StaffAbility;
use App\Models\PromoCode;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/**
 * Promo codes (P71). One that an order has stays, switched off if need be: the order says what it took off.
 */
class PromoCodePolicy extends StaffPolicy
{
    protected function ability(): StaffAbility
    {
        return StaffAbility::Configure;
    }

    public function delete(User $user, Model $record): bool
    {
        return $record instanceof PromoCode && ! $record->isUsed() && parent::delete($user, $record);
    }

    public function deleteAny(User $user): bool
    {
        return false;
    }
}
