<?php

namespace App\Api\Webhooks;

use App\Api\Resources\BillingResource;
use App\Api\Resources\DomainResource;
use App\Api\Resources\Moment;
use App\Api\Resources\OrderResource;
use App\Api\Resources\ZoneResource;
use App\Enums\OrderItemStatus;
use App\Enums\OrderItemType;
use App\Enums\PaymentGateway;
use App\Enums\PaymentStatus;
use App\Enums\RefundStatus;
use App\Enums\WebhookDeliveryStatus;
use App\Enums\WebhookEventType;
use App\Jobs\DeliverWebhook;
use App\Models\DnsZoneChange;
use App\Models\Domain;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payment;
use App\Models\Refund;
use App\Models\WebhookEndpoint;
use App\Models\WebhookEvent;
use App\Renewals\ExpiryDates;
use Closure;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * What happens in an account, for the webhooks that listen (P74). App\Observers\WebhookObserver calls it where a record changes,
 * so it makes no difference who changed it: a page, a program, a payment gateway or staff. The body is written down in the same
 * transaction, and sent once that is through. Telling others must never get in the way of the thing itself.
 */
class WebhookEvents
{
    public function orderPaid(Order $order): void
    {
        $this->tell($order->account_id, WebhookEventType::OrderPaid, fn (): array => ['order' => OrderResource::of($order->fresh(['items']) ?? $order)]);
    }

    /**
     * A domain of an order is done, or came to nothing.
     */
    public function orderItemEnded(OrderItem $item): void
    {
        $done = $item->status === OrderItemStatus::Completed;
        $type = match ($item->type) {
            OrderItemType::Register => $done ? WebhookEventType::DomainRegistered : WebhookEventType::RegistrationFailed,
            // A restored domain comes back with a year's renewal.
            OrderItemType::Renew, OrderItemType::Restore => $done ? WebhookEventType::DomainRenewed : WebhookEventType::RenewalFailed,
            OrderItemType::Transfer => $done ? WebhookEventType::DomainTransferred : WebhookEventType::TransferFailed,
            OrderItemType::CreditTopUp => null,
        };
        $order = $item->order()->first();

        if ($type === null || $order === null) {
            return;
        }

        $this->tell($order->account_id, $type, function () use ($item, $order, $done): ?array {
            $about = ['order_id' => (string) $order->getAttribute('uuid')];

            if (! $done) {
                return ['name' => (string) $item->domain_name] + $about;
            }

            $domain = $item->domain()->first();

            return $domain === null ? null : ['domain' => DomainResource::of($domain)] + $about;
        });
    }

    public function dnsChanged(DnsZoneChange $change): void
    {
        $zone = $change->zone()->first();

        if ($zone !== null) {
            $this->tell((int) $zone->getAttribute('account_id'), WebhookEventType::DnsChanged, fn (): array => [
                'name' => (string) $zone->getAttribute('name'),
                'change' => ZoneResource::change($change),
            ]);
        }
    }

    /**
     * Credit that is spent isn't money that arrives.
     */
    public function paymentReceived(Payment $payment): void
    {
        if ($payment->gateway !== PaymentGateway::AccountCredit && $payment->status === PaymentStatus::Completed) {
            $this->tell((int) $payment->getAttribute('account_id'), WebhookEventType::PaymentReceived, fn (): array => ['payment' => BillingResource::payment($payment)]);
        }
    }

    public function refunded(Refund $refund): void
    {
        if ($refund->status === RefundStatus::Completed) {
            $this->tell((int) $refund->getAttribute('account_id'), WebhookEventType::RefundCompleted, fn (): array => ['refund' => BillingResource::refund($refund)]);
        }
    }

    /**
     * One of the reminders of P42 is due.
     */
    public function expiring(Domain $domain, string $notice, ExpiryDates $dates): void
    {
        $this->tell($domain->account_id, WebhookEventType::DomainExpiring, fn (): array => [
            'domain' => DomainResource::of($domain),
            'notice' => $notice,
            'days_left' => $dates->daysLeft(now()),
        ]);
    }

    /**
     * The button in the client area: to this webhook only, whatever it listens to.
     */
    public function test(WebhookEndpoint $webhook): WebhookEvent
    {
        return $this->write(new Collection([$webhook]), $webhook->account_id, WebhookEventType::Test, ['message' => 'Your webhook works.']);
    }

    /**
     * @param  Closure(): (array<string, mixed>|null)  $data  Only asked for when somebody listens
     */
    private function tell(int $account, WebhookEventType $type, Closure $data): void
    {
        try {
            $listening = WebhookEndpoint::query()->where('account_id', $account)->where('enabled', true)->get()
                ->filter(fn (WebhookEndpoint $webhook): bool => $webhook->listensTo($type));
            $told = $listening->isEmpty() ? null : $data();

            if ($told !== null) {
                $this->write($listening, $account, $type, $told);
            }
        } catch (Throwable $error) {
            report($error);
        }
    }

    /**
     * @param  Collection<int, WebhookEndpoint>  $webhooks
     * @param  array<string, mixed>  $data
     */
    private function write(Collection $webhooks, int $account, WebhookEventType $type, array $data): WebhookEvent
    {
        return DB::transaction(function () use ($webhooks, $account, $type, $data): WebhookEvent {
            $id = (string) Str::uuid7();
            $event = WebhookEvent::create([
                'uuid' => $id,
                'account_id' => $account,
                'type' => $type,
                'payload' => json_encode(['id' => $id, 'type' => $type->value, 'timestamp' => Moment::now(), 'data' => $data], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            ]);

            foreach ($webhooks as $webhook) {
                $delivery = $event->deliveries()->create([
                    'webhook_endpoint_id' => $webhook->id,
                    'status' => WebhookDeliveryStatus::Pending,
                    'next_attempt_at' => now(),
                ]);
                DeliverWebhook::dispatch($delivery->id)->afterCommit();
            }

            return $event;
        });
    }
}
