<?php

namespace App\Api\Webhooks;

use App\ClientArea\ClientAreaProblem;
use App\Enums\WebhookEventType;
use App\Models\Account;
use App\Models\User;
use App\Models\WebhookEndpoint;
use App\Security\SecurityAlerts;
use App\Support\Audit;
use Illuminate\Support\Facades\DB;

/**
 * The webhooks of an account (P74), set up in the client area by its owners and technical members. The owners hear of each new
 * one: it sends word of the account's orders and domains to another server.
 */
class Webhooks
{
    public function __construct(private readonly SecurityAlerts $alerts) {}

    /**
     * @param  list<WebhookEventType>  $events
     * @return array{0: WebhookEndpoint, 1: string} With the secret, which is shown this once
     *
     * @throws ClientAreaProblem
     */
    public function create(Account $account, User $user, string $url, array $events): array
    {
        $this->guard($account, $user);
        $url = WebhookAddress::clean($url);
        $this->guardEvents($events);

        // Also when the page with the secret is loaded again, which sends the form a second time.
        if ($account->webhooks()->where('url', $url)->exists()) {
            throw new ClientAreaProblem(__('There is a webhook for this address already.'));
        }

        if ($account->webhooks()->count() >= config()->integer('northname.webhooks.per_account')) {
            throw new ClientAreaProblem(__('This account has as many webhooks as it can have. Remove one you no longer need first.'));
        }

        $secret = Signature::newSecret();

        $webhook = DB::transaction(function () use ($account, $user, $url, $events, $secret): WebhookEndpoint {
            $webhook = $account->webhooks()->create([
                'created_by' => $user->id,
                'url' => $url,
                'events' => self::values($events),
                'secret' => $secret,
                'enabled' => true,
            ]);
            Audit::record('webhook.created', $user, ['webhook' => $webhook->uuid, 'host' => $webhook->host(), 'events' => $webhook->events], $account->id);
            $this->alerts->webhookAdded($account, $user, $webhook->host());

            return $webhook;
        });

        return [$webhook, $secret];
    }

    /**
     * @param  list<WebhookEventType>  $events
     *
     * @throws ClientAreaProblem
     */
    public function update(WebhookEndpoint $webhook, User $user, string $url, array $events): void
    {
        $account = $webhook->account()->firstOrFail();
        $this->guard($account, $user);
        $url = WebhookAddress::clean($url);
        $this->guardEvents($events);
        $before = $webhook->host();

        DB::transaction(function () use ($webhook, $account, $user, $url, $events, $before): void {
            $webhook->update(['url' => $url, 'events' => self::values($events)]);
            Audit::record('webhook.changed', $user, ['webhook' => $webhook->uuid, 'host' => $webhook->host(), 'events' => $webhook->events], $account->id);

            // Another server hears of the account from now on, just as with a new one.
            if ($webhook->host() !== $before) {
                $this->alerts->webhookAdded($account, $user, $webhook->host());
            }
        });
    }

    /**
     * @throws ClientAreaProblem
     */
    public function switch(WebhookEndpoint $webhook, User $user, bool $on): void
    {
        $account = $webhook->account()->firstOrFail();
        $this->guard($account, $user);

        DB::transaction(function () use ($webhook, $account, $user, $on): void {
            $webhook->update(['enabled' => $on, 'switched_off_at' => null, 'failing_since' => null]);

            if (! $on) {
                Deliveries::dropWaiting($webhook);
            }

            Audit::record($on ? 'webhook.switched_on' : 'webhook.switched_off', $user, ['webhook' => $webhook->uuid, 'host' => $webhook->host()], $account->id);
        });
    }

    /**
     * A new secret. For a day deliveries carry the signatures of both, so that the customer's server can change over without
     * missing one.
     *
     * @throws ClientAreaProblem
     */
    public function renewSecret(WebhookEndpoint $webhook, User $user): string
    {
        $account = $webhook->account()->firstOrFail();
        $this->guard($account, $user);
        $secret = Signature::newSecret();

        DB::transaction(function () use ($webhook, $account, $user, $secret): void {
            $webhook->update([
                'secret' => $secret,
                'previous_secret' => $webhook->secret,
                'previous_secret_until' => now()->addHours(config()->integer('northname.webhooks.old_secret_hours')),
            ]);
            Audit::record('webhook.secret_renewed', $user, ['webhook' => $webhook->uuid, 'host' => $webhook->host()], $account->id);
        });

        return $secret;
    }

    /**
     * With its log.
     *
     * @throws ClientAreaProblem
     */
    public function delete(WebhookEndpoint $webhook, User $user): void
    {
        $account = $webhook->account()->firstOrFail();
        $this->guard($account, $user);

        DB::transaction(function () use ($webhook, $account, $user): void {
            Audit::record('webhook.deleted', $user, ['webhook' => $webhook->uuid, 'host' => $webhook->host()], $account->id);
            $webhook->delete();
        });
    }

    /**
     * Staff take away one that harms the service or somebody else's server. The owners hear that it was us.
     */
    public function deleteByStaff(WebhookEndpoint $webhook, User $staff, string $reason): void
    {
        $account = $webhook->account()->firstOrFail();

        DB::transaction(function () use ($webhook, $account, $staff, $reason): void {
            Audit::record('webhook.deleted', $staff, ['webhook' => $webhook->uuid, 'host' => $webhook->host(), 'reason' => $reason], $account->id);
            $this->alerts->webhookRemoved($account, $webhook->host());
            $webhook->delete();
        });
    }

    /**
     * @throws ClientAreaProblem
     */
    public function guard(Account $account, User $user): void
    {
        if ($user->roleIn($account)?->managesDomains() !== true) {
            throw new ClientAreaProblem(__('Only the account’s owners and technical members can do this.'));
        }
    }

    /**
     * @param  list<WebhookEventType>  $events
     *
     * @throws ClientAreaProblem
     */
    private function guardEvents(array $events): void
    {
        if ($events === []) {
            throw new ClientAreaProblem(__('Choose at least one thing to hear about.'));
        }
    }

    /**
     * @param  list<WebhookEventType>  $events
     * @return list<string>
     */
    private static function values(array $events): array
    {
        return array_map(fn (WebhookEventType $type): string => $type->value, $events);
    }
}
