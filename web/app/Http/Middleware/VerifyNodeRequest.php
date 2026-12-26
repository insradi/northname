<?php

namespace App\Http\Middleware;

use App\Node\NodeSignature;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Guards the internal APIs, node's (P24) and the service box's (P60): only the internal vhost, a fresh timestamp, a
 * signature made with that API's secret and a nonce never seen before. Responses are signed too, so the other side can
 * trust what it receives. Each API has its own section in the configuration, with its own secret and marker.
 */
class VerifyNodeRequest
{
    public function handle(Request $request, Closure $next, string $api = 'node_api'): Response
    {
        if ($request->server(config()->string("northname.{$api}.internal_marker")) !== '1') {
            return new JsonResponse(['error' => 'not_found'], 404);
        }

        $secret = config("northname.{$api}.secret");

        if (! is_string($secret) || strlen($secret) < 32) {
            Log::error("The secret of northname.{$api} is not set; that API refuses all requests.");

            return new JsonResponse(['error' => 'not_configured'], 503);
        }

        $timestamp = (string) $request->headers->get(NodeSignature::HEADER_TIMESTAMP, '');
        $nonce = (string) $request->headers->get(NodeSignature::HEADER_NONCE, '');
        $signature = (string) $request->headers->get(NodeSignature::HEADER_SIGNATURE, '');
        $skew = config()->integer("northname.{$api}.max_clock_skew_seconds");

        if (! ctype_digit($timestamp) || abs(now()->getTimestamp() - (int) $timestamp) > $skew) {
            return $this->reject($request, 'timestamp');
        }

        // The signature speaks for the path and the body. Nothing of ours has anything after a "?", so nothing may come in there.
        if ((string) $request->getQueryString() !== '') {
            return $this->reject($request, 'query');
        }

        if (preg_match('/^[A-Za-z0-9_-]{16,64}$/D', $nonce) !== 1 || preg_match('/^[0-9a-f]{64}$/D', $signature) !== 1) {
            return $this->reject($request, 'headers');
        }

        $expected = NodeSignature::sign($secret, NodeSignature::requestPayload(
            $request->method(),
            $request->getPathInfo(),
            $timestamp,
            $nonce,
            $request->getContent(),
        ));

        if (! hash_equals($expected, $signature)) {
            return $this->reject($request, 'signature');
        }

        // Only signed requests reach the nonce store, so unsigned noise can't fill it.
        if (! Cache::add("internal-api-nonce:{$api}:{$nonce}", true, $skew * 2)) {
            return $this->reject($request, 'replayed nonce');
        }

        $response = $next($request);

        $response->headers->set(NodeSignature::HEADER_RESPONSE_SIGNATURE, NodeSignature::sign(
            $secret,
            NodeSignature::responsePayload($response->getStatusCode(), $nonce, (string) $response->getContent()),
        ));

        return $response;
    }

    private function reject(Request $request, string $reason): JsonResponse
    {
        Log::warning('Rejected an internal API request.', ['reason' => $reason, 'ip' => $request->ip(), 'path' => $request->getPathInfo()]);

        return new JsonResponse(['error' => 'unauthorized'], 401);
    }
}
