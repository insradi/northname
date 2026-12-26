<?php

namespace App\Payments\BtcPay;

use App\Settings\Groups\PaymentSettings;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * BTCPay Server Greenfield API (P33), on the shop's own server: the store, invoices, their payments and refunds (pull
 * payments). Server URL, store ID and API key come from Admin → Settings → Payments. Error messages carry BTCPay's
 * own code and message only, never the key.
 */
class BtcPayApi
{
    public function __construct(private readonly PaymentSettings $settings) {}

    public function storeId(): string
    {
        return $this->settings->btcpayStoreId();
    }

    /**
     * @return array<array-key, mixed>
     */
    public function store(): array
    {
        return $this->send('get', $this->storePath());
    }

    /**
     * The API key's own description, including its permissions.
     *
     * @return array<array-key, mixed>
     */
    public function currentKey(): array
    {
        return $this->send('get', '/api/v1/api-keys/current');
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<array-key, mixed>
     */
    public function createInvoice(array $body): array
    {
        return $this->send('post', $this->storePath().'/invoices', $body);
    }

    /**
     * @return array<array-key, mixed>
     */
    public function invoice(string $invoiceId): array
    {
        return $this->send('get', $this->storePath().'/invoices/'.rawurlencode($invoiceId));
    }

    /**
     * Each payment method of the invoice (on-chain, Lightning) with its rate and the payments received.
     *
     * @return array<array-key, mixed>
     */
    public function paymentMethods(string $invoiceId): array
    {
        return $this->send('get', $this->storePath().'/invoices/'.rawurlencode($invoiceId).'/payment-methods');
    }

    /**
     * The store's own record of a window (P36's reconciliation), newest first.
     *
     * @return array<array-key, mixed>
     */
    public function invoices(int $startTimestamp, int $endTimestamp): array
    {
        return $this->send('get', $this->storePath().'/invoices?'.http_build_query([
            'startDate' => $startTimestamp,
            'endDate' => $endTimestamp,
        ]));
    }

    /**
     * Creates a pull payment that the customer claims to their own wallet.
     *
     * @param  array<string, mixed>  $body
     * @return array<array-key, mixed>
     */
    public function refundInvoice(string $invoiceId, array $body): array
    {
        return $this->send('post', $this->storePath().'/invoices/'.rawurlencode($invoiceId).'/refund', $body);
    }

    private function storePath(): string
    {
        return '/api/v1/stores/'.rawurlencode($this->storeId());
    }

    /**
     * @param  array<string, mixed>  $body
     * @return array<array-key, mixed>
     */
    private function send(string $method, string $path, array $body = []): array
    {
        try {
            $response = $method === 'get'
                ? $this->client()->get($path)
                : $this->client()->post($path, $body);
        } catch (ConnectionException) {
            throw new BtcPayError('Could not reach the BTCPay server.');
        }

        if (! $response->successful()) {
            throw self::error($response);
        }

        $json = $response->json();

        return is_array($json) ? $json : [];
    }

    private function client(): PendingRequest
    {
        return Http::baseUrl(rtrim($this->settings->btcpayUrl(), '/'))
            ->timeout(20)
            ->acceptJson()
            ->asJson()
            ->withHeaders(['Authorization' => 'token '.$this->settings->btcpayApiKey()]);
    }

    private static function error(Response $response): BtcPayError
    {
        $code = $response->json('code');
        $message = $response->json('message') ?? $response->json('0.message');

        return new BtcPayError(sprintf(
            'BTCPay refused the request (HTTP %d%s).',
            $response->status(),
            implode('', array_map(fn (string $part): string => ': '.mb_substr($part, 0, 160), array_filter([is_string($code) ? $code : null, is_string($message) ? $message : null]))),
        ), is_string($code) ? $code : null, $response->status());
    }
}
