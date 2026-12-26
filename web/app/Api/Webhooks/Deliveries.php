<?php

namespace App\Api\Webhooks;

use App\Enums\WebhookDeliveryStatus;
use App\Jobs\DeliverWebhook;
use App\Models\User;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use App\Notifications\WebhookSwitchedOff;
use App\Support\Audit;
use App\Support\Brand;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/**
 * Sends what the webhooks are to hear (P74): each delivery is signed, tried at once, and tried again with growing pauses for a day
 * (`northname.webhooks.retry_after`). A webhook where nothing has got through for days is switched off, and its people are told.
 */
class Deliveries
{
    /** A try that never came back (the worker died) counts as failed after this, and the next one is due. */
    private const LOST_AFTER_SECONDS = 120;

    public function __construct(
        private readonly WebhookAddress $address,
        private readonly WebhookTransport $transport,
    ) {}

    /**
     * One try, if the delivery is still waiting for one.
     */
    public function attempt(int $id): void
    {
        // Taken in one step, so that two workers never send the same try.
        $taken = WebhookDelivery::query()->whereKey($id)
            ->where('status', WebhookDeliveryStatus::Pending->value)
            ->where('next_attempt_at', '<=', now())
            ->update(['attempts' => DB::raw('attempts + 1'), 'last_attempt_at' => now(), 'next_attempt_at' => now()->addSeconds(self::LOST_AFTER_SECONDS)]);
        $delivery = $taken === 1 ? WebhookDelivery::query()->with(['endpoint', 'event'])->find($id) : null;

        if ($delivery === null || $delivery->endpoint === null || $delivery->event === null) {
            return;
        }

        $webhook = $delivery->endpoint;

        if (! $webhook->enabled) {
            $delivery->update(['status' => WebhookDeliveryStatus::Dropped, 'next_attempt_at' => null]);

            return;
        }

        $started = hrtime(true);
        $status = null;

        try {
            $status = $this->transport->post(
                $webhook->url,
                $this->address->resolve($webhook->url),
                ['Content-Type' => 'application/json', 'User-Agent' => Brand::fileName('webhooks/1.0')] + Signature::headers($webhook, $delivery->event->uuid, now()->getTimestamp(), $delivery->event->payload),
                $delivery->event->payload,
            );
            $problem = $status >= 200 && $status < 300 ? null : WebhookProblem::REFUSED;
        } catch (WebhookProblem $failure) {
            $problem = $failure->reason;
        }

        $delivery->fill(['response_status' => $status, 'problem' => $problem, 'duration_ms' => intdiv(hrtime(true) - $started, 1_000_000)]);

        if ($problem === null) {
            $delivery->fill(['status' => WebhookDeliveryStatus::Delivered, 'delivered_at' => now(), 'next_attempt_at' => null])->save();
            $webhook->update(['last_delivered_at' => now(), 'failing_since' => null]);

            return;
        }

        $this->failed($delivery, $webhook);
    }

    /**
     * Starts every delivery whose next try is due (`webhooks:deliver`, every minute).
     */
    public function startDue(): int
    {
        $due = WebhookDelivery::query()
            ->where('status', WebhookDeliveryStatus::Pending->value)
            ->where('next_attempt_at', '<=', now())
            ->orderBy('next_attempt_at')
            ->limit(500)
            ->pluck('id');

        foreach ($due as $id) {
            DeliverWebhook::dispatch((int) $id);
        }

        return $due->count();
    }

    /**
     * The same event once more, as a delivery of its own: the log keeps how the first one went.
     */
    public function resend(WebhookDelivery $delivery): WebhookDelivery
    {
        $again = WebhookDelivery::create([
            'webhook_endpoint_id' => $delivery->webhook_endpoint_id,
            'webhook_event_id' => $delivery->webhook_event_id,
            'status' => WebhookDeliveryStatus::Pending,
            'next_attempt_at' => now(),
        ]);
        DeliverWebhook::dispatch($again->id)->afterCommit();

        return $again;
    }

    private function failed(WebhookDelivery $delivery, WebhookEndpoint $webhook): void
    {
        $pauses = array_values(array_map(intval(...), config()->array('northname.webhooks.retry_after')));
        $pause = $pauses[$delivery->attempts - 1] ?? null;
        $delivery->fill($pause === null
            ? ['status' => WebhookDeliveryStatus::Failed, 'next_attempt_at' => null]
            : ['next_attempt_at' => now()->addSeconds($pause)])->save();

        if ($webhook->failing_since === null) {
            $webhook->update(['failing_since' => now()]);
        }

        if ($pause === null && $webhook->failing_since?->lte(now()->subDays(config()->integer('northname.webhooks.switch_off_after_days')))) {
            $this->switchOff($webhook);
        }
    }

    /**
     * Nothing has got through for days: whoever set it up has to look at it.
     */
    private function switchOff(WebhookEndpoint $webhook): void
    {
        $account = $webhook->account()->firstOrFail();
        $webhook->update(['enabled' => false, 'switched_off_at' => now()]);
        self::dropWaiting($webhook);
        Audit::record('webhook.switched_off', null, ['webhook' => $webhook->uuid, 'host' => $webhook->host()], $account->id);

        $people = $account->users()->wherePivotIn('role', ['owner', 'technical'])->orderBy('users.id')->get();
        $maker = $webhook->createdBy()->first();

        if ($maker instanceof User && $maker->roleIn($account) !== null) {
            $people->push($maker);
        }

        Notification::send($people->unique('id'), new WebhookSwitchedOff($webhook->uuid, $webhook->host(), $account->name));
    }

    /**
     * What hasn't got through yet to a webhook that is switched off never will.
     */
    public static function dropWaiting(WebhookEndpoint $webhook): void
    {
        $webhook->deliveries()->where('status', WebhookDeliveryStatus::Pending->value)->update(['status' => WebhookDeliveryStatus::Dropped->value, 'next_attempt_at' => null]);
    }
}
