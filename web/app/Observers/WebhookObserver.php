<?php

namespace App\Observers;

use App\Api\Webhooks\WebhookEvents;
use App\Enums\OrderItemStatus;
use App\Enums\PaymentStatus;
use App\Models\DnsZoneChange;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\Refund;
use Illuminate\Database\Eloquent\Model;

/**
 * Notices what customers' webhooks want to hear about (P74), at the records themselves. Registered in AppServiceProvider for the
 * models named here.
 */
class WebhookObserver
{
    public const MODELS = [Order::class, OrderItem::class, Payment::class, Refund::class, DnsZoneChange::class];

    public function __construct(private readonly WebhookEvents $events) {}

    public function created(Model $model): void
    {
        match (true) {
            $model instanceof DnsZoneChange => $this->events->dnsChanged($model),
            $model instanceof Payment => $this->events->paymentReceived($model),
            $model instanceof Refund => $this->events->refunded($model),
            default => null,
        };
    }

    public function updated(Model $model): void
    {
        match (true) {
            $model instanceof Order && $model->wasChanged('paid_at') && $model->getAttribute('paid_at') !== null => $this->events->orderPaid($model),
            $model instanceof OrderItem && $model->wasChanged('status') && in_array($model->status, [OrderItemStatus::Completed, OrderItemStatus::Failed], true) => $this->events->orderItemEnded($model),
            // Only when it arrives: a refund that is taken back makes a payment "completed" a second time.
            $model instanceof Payment && $model->wasChanged('status') && $model->getOriginal('status') === PaymentStatus::Pending => $this->events->paymentReceived($model),
            $model instanceof Refund && $model->wasChanged('status') => $this->events->refunded($model),
            default => null,
        };
    }
}
