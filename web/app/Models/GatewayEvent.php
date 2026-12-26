<?php

namespace App\Models;

use App\Enums\PaymentGateway;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * A webhook delivery from a payment gateway, kept so a repeated delivery is handled once. No payload.
 *
 * @property PaymentGateway $gateway
 */
#[Fillable(['gateway', 'event_id', 'type', 'resource_id', 'outcome', 'note'])]
class GatewayEvent extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'gateway' => PaymentGateway::class,
        ];
    }
}
