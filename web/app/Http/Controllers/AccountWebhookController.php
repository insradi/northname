<?php

namespace App\Http\Controllers;

use App\Api\Webhooks\Deliveries;
use App\Api\Webhooks\WebhookEvents;
use App\Api\Webhooks\Webhooks;
use App\ClientArea\ClientAreaProblem;
use App\Enums\WebhookEventType;
use App\Http\Controllers\Concerns\UsesCurrentAccount;
use App\Models\WebhookDelivery;
use App\Models\WebhookEndpoint;
use Closure;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * An account's webhooks (P74, App\Api\Webhooks): setting one up, its log, trying it out and sending things again.
 */
class AccountWebhookController
{
    use UsesCurrentAccount;

    public function __construct(private readonly Webhooks $webhooks) {}

    public function store(Request $request): Response
    {
        [$url, $events] = $this->input($request, 'webhook');

        try {
            [$webhook, $secret] = $this->webhooks->create($this->currentAccount($request), $this->customer($request), $url, $events);
        } catch (ClientAreaProblem $problem) {
            throw ValidationException::withMessages(['url' => $problem->getMessage()])->errorBag('webhook');
        }

        return $this->secret($webhook, $secret);
    }

    public function show(Request $request, WebhookEndpoint $webhook): View
    {
        // A link in an email opens the account the webhook belongs to.
        $account = $this->memberOf($request, $webhook->account_id);

        return view('account.webhook', [
            'webhook' => $webhook,
            'deliveries' => $webhook->deliveries()->with('event')->orderByDesc('id')->paginate(config()->integer('northname.client_area.per_page')),
            'canManage' => $this->customer($request)->roleIn($account)?->managesDomains() === true,
            'events' => WebhookEventType::choices(),
        ]);
    }

    public function update(Request $request, WebhookEndpoint $webhook): RedirectResponse
    {
        $this->ofAccount($request, $webhook);
        [$url, $events] = $this->input($request, 'webhook');

        return $this->after($webhook, 'url', 'webhook', fn () => $this->webhooks->update($webhook, $this->customer($request), $url, $events), __('Saved.'));
    }

    public function switch(Request $request, WebhookEndpoint $webhook): RedirectResponse
    {
        $this->ofAccount($request, $webhook);
        $on = (bool) $request->validateWithBag('webhookState', ['on' => ['required', 'boolean']])['on'];

        return $this->after($webhook, 'on', 'webhookState', fn () => $this->webhooks->switch($webhook, $this->customer($request), $on), $on
            ? __('The webhook is on.')
            : __('The webhook is off. What happens meanwhile isn’t sent later.'));
    }

    public function renewSecret(Request $request, WebhookEndpoint $webhook): Response
    {
        $this->ofAccount($request, $webhook);

        try {
            return $this->secret($webhook, $this->webhooks->renewSecret($webhook, $this->customer($request)), renewed: true);
        } catch (ClientAreaProblem $problem) {
            throw ValidationException::withMessages(['on' => $problem->getMessage()])->errorBag('webhookState');
        }
    }

    public function test(Request $request, WebhookEndpoint $webhook, WebhookEvents $events): RedirectResponse
    {
        $this->ofAccount($request, $webhook);

        return $this->after($webhook, 'on', 'webhookState', function () use ($request, $webhook, $events): void {
            $this->webhooks->guard($this->currentAccount($request), $this->customer($request));
            $events->test($webhook);
        }, __('The test is on its way. Load the page again to see how it went.'));
    }

    public function resend(Request $request, WebhookEndpoint $webhook, string $delivery, Deliveries $deliveries): RedirectResponse
    {
        $this->ofAccount($request, $webhook);
        $found = $webhook->deliveries()->where('uuid', $delivery)->firstOrFail();

        return $this->after($webhook, 'on', 'webhookState', function () use ($request, $found, $deliveries): WebhookDelivery {
            $this->webhooks->guard($this->currentAccount($request), $this->customer($request));

            return $deliveries->resend($found);
        }, __('It is on its way again. Load the page again to see how it went.'));
    }

    public function destroy(Request $request, WebhookEndpoint $webhook): RedirectResponse
    {
        $this->ofAccount($request, $webhook);

        try {
            $this->webhooks->delete($webhook, $this->customer($request));
        } catch (ClientAreaProblem $problem) {
            throw ValidationException::withMessages(['on' => $problem->getMessage()])->errorBag('webhookState');
        }

        return redirect()->route('account.api')->with('status', __('The webhook at :host is removed.', ['host' => $webhook->host()]));
    }

    /**
     * Another account's webhook isn't found at all.
     */
    private function ofAccount(Request $request, WebhookEndpoint $webhook): void
    {
        abort_unless($webhook->account_id === $this->currentAccount($request)->id, 404);
    }

    /**
     * @return array{0: string, 1: list<WebhookEventType>}
     */
    private function input(Request $request, string $bag): array
    {
        $data = $request->validateWithBag($bag, [
            'url' => ['required', 'string', 'max:500'],
            'events' => ['required', 'array'],
            'events.*' => [Rule::enum(WebhookEventType::class)->except([WebhookEventType::Test])],
        ], ['events.required' => __('Choose at least one thing to hear about.')], ['url' => __('Address')]);

        return [(string) $data['url'], array_map(fn (mixed $event): WebhookEventType => WebhookEventType::from((string) $event), array_values(array_unique((array) $data['events'])))];
    }

    /**
     * The secret, on the page that answers the form and nowhere else, like a new token.
     */
    private function secret(WebhookEndpoint $webhook, string $secret, bool $renewed = false): Response
    {
        return response()
            ->view('account.webhook-secret', ['webhook' => $webhook, 'secret' => $secret, 'renewed' => $renewed])
            ->header('Cache-Control', 'no-store, private');
    }

    private function after(WebhookEndpoint $webhook, string $field, string $bag, Closure $do, string $status): RedirectResponse
    {
        try {
            $do();
        } catch (ClientAreaProblem $problem) {
            throw ValidationException::withMessages([$field => $problem->getMessage()])->errorBag($bag);
        }

        return redirect()->route('account.webhooks.show', $webhook)->with('status', $status);
    }
}
