<?php

namespace Northname\EppWorker\Node;

/**
 * One HTTP POST. Behind an interface so tests can play server without a web server.
 */
interface HttpTransport
{
    /**
     * @param  array<string, string>  $headers
     *
     * @throws NodeApiException When the request doesn't get an HTTP answer at all
     */
    public function post(string $url, array $headers, string $body, int $timeoutSeconds): HttpResponse;
}
