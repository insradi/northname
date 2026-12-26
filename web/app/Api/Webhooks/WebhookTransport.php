<?php

namespace App\Api\Webhooks;

/**
 * Carries a delivery to the customer's server (P74). CurlTransport does it for real; tests keep it in memory.
 */
interface WebhookTransport
{
    /**
     * @param  list<string>  $addresses  Where the name leads, as WebhookAddress has checked it: nowhere else may be connected to
     * @param  array<string, string>  $headers
     * @return int The status the server answered with
     *
     * @throws WebhookProblem When there was no answer
     */
    public function post(string $url, array $addresses, array $headers, string $body): int;
}
