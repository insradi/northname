<?php

namespace App\Payments\PayPal;

use App\Settings\Groups\PaymentSettings;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * PayPal REST API (P32): OAuth client credentials, Orders v2, capture refunds and webhook signature checks.
 *
 * Credentials come from Admin → Settings → Payments, and the sandbox switch picks the host. Error messages carry
 * PayPal's error name and debug ID only, never the request, the token or the credentials.
 */
class PayPalApi
{
    public const SANDBOX_URL = 'https://api-m.sandbox.paypal.com';

    public const LIVE_URL = 'https://api-m.paypal.com';

    public function __construct(private readonly PaymentSettings $settings) {}

    public function baseUrl(): string
    {
        return $this->settings->paypalSandbox() ? self::SANDBOX_URL : self::LIVE_URL;
    }

    public function accessToken(): string
    {
        $clientId = $this->settings->paypalClientId();
        $secret = $this->settings->paypalClientSecret();
        $key = 'paypal:token:'.hash('sha256', $this->baseUrl().'|'.$clientId.'|'.$secret);

        $token = Cache::get($key);

        if (is_string($token) && $token !== '') {
            return $token;
        }

        try {
            $response = Http::baseUrl($this->baseUrl())
                ->timeout(20)
                ->acceptJson()
                ->asForm()
                ->withBasicAuth($clientId, $secret)
                ->post('/v1/oauth2/token', ['grant_type' => 'client_credentials']);
        } catch (ConnectionException) {
            throw new PayPalError('Could not reach PayPal.');
        }

        if (! $response->successful() || ! is_string($response->json('access_token'))) {
            throw PayPalError::fromResponse('sign-in', $response);
        }

        $token = (string) $response->json('access_token');
        $expiresIn = (int) $response->json('expires_in', 3600);
        Cache::put($key, $token, max(60, $expiresIn - 120));

        return $token;
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    public function createOrder(array $body, string $requestId): array
    {
        return $this->send('post', '/v2/checkout/orders', $body, $requestId);
    }

    /**
     * @return array<string, mixed>
     */
    public function getOrder(string $orderId): array
    {
        return $this->send('get', '/v2/checkout/orders/'.rawurlencode($orderId));
    }

    /**
     * @return array<string, mixed>
     */
    public function captureOrder(string $orderId, string $requestId): array
    {
        return $this->send('post', '/v2/checkout/orders/'.rawurlencode($orderId).'/capture', [], $requestId);
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    public function refundCapture(string $captureId, array $body, string $requestId): array
    {
        return $this->send('post', '/v2/payments/captures/'.rawurlencode($captureId).'/refund', $body, $requestId);
    }

    /**
     * PayPal's own record of one day (P36's reconciliation). The app needs the **Transaction Search** permission;
     * without it PayPal answers with an authorisation error, which the caller reports rather than swallows.
     *
     * @return list<array<string, mixed>> `transaction_info` of every transaction in the window
     */
    public function transactions(string $startDate, string $endDate): array
    {
        $transactions = [];
        $page = 1;

        do {
            $response = $this->send('get', '/v1/reporting/transactions?'.http_build_query([
                'start_date' => $startDate,
                'end_date' => $endDate,
                'fields' => 'transaction_info',
                'page_size' => 100,
                'page' => $page,
            ]));

            foreach ($response['transaction_details'] ?? [] as $detail) {
                $info = is_array($detail) ? ($detail['transaction_info'] ?? null) : null;

                if (is_array($info)) {
                    $transactions[] = $info;
                }
            }

            $totalPages = (int) ($response['total_pages'] ?? 1);
            $page++;
        } while ($page <= $totalPages && $page <= 20);

        return $transactions;
    }

    /**
     * Asks PayPal whether a webhook delivery is genuine. The event is passed on exactly as received: re-encoding the
     * JSON can change it and make a genuine delivery fail the check.
     *
     * @param  array<string, string|null>  $headers  PayPal's transmission headers, lower-case names
     */
    public function verifyWebhook(array $headers, string $rawBody, string $webhookId): bool
    {
        $fields = [
            'auth_algo' => $headers['paypal-auth-algo'] ?? null,
            'cert_url' => $headers['paypal-cert-url'] ?? null,
            'transmission_id' => $headers['paypal-transmission-id'] ?? null,
            'transmission_sig' => $headers['paypal-transmission-sig'] ?? null,
            'transmission_time' => $headers['paypal-transmission-time'] ?? null,
            'webhook_id' => $webhookId,
        ];

        foreach ($fields as $value) {
            if (! is_string($value) || $value === '') {
                return false;
            }
        }

        if (! json_validate($rawBody)) {
            return false;
        }

        $encoded = json_encode($fields, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        $payload = substr($encoded, 0, -1).',"webhook_event":'.$rawBody.'}';

        try {
            $response = $this->client()
                ->withBody($payload, 'application/json')
                ->post('/v1/notifications/verify-webhook-signature');
        } catch (ConnectionException) {
            throw new PayPalError('Could not reach PayPal to verify a webhook.');
        }

        if (! $response->successful()) {
            throw PayPalError::fromResponse('webhook check', $response);
        }

        return $response->json('verification_status') === 'SUCCESS';
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<string, mixed>
     */
    private function send(string $method, string $path, array $body = [], ?string $requestId = null): array
    {
        $request = $this->client()->withHeaders(array_filter([
            'Prefer' => 'return=representation',
            // Makes a repeated create, capture or refund return the first result instead of doing it again.
            'PayPal-Request-Id' => $requestId,
        ]));

        try {
            $response = $method === 'get'
                ? $request->get($path)
                : $request->withBody($body === [] ? '{}' : json_encode($body, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), 'application/json')->post($path);
        } catch (ConnectionException) {
            throw new PayPalError('Could not reach PayPal.');
        }

        if (! $response->successful()) {
            throw PayPalError::fromResponse($path, $response);
        }

        $json = $response->json();

        return is_array($json) ? $json : [];
    }

    private function client(): PendingRequest
    {
        return Http::baseUrl($this->baseUrl())
            ->timeout(30)
            ->acceptJson()
            ->withToken($this->accessToken());
    }
}
