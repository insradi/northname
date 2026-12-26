<?php

namespace App\Payments\PayPal;

use Illuminate\Http\Client\Response;
use RuntimeException;

/**
 * A PayPal call that failed. The message is safe for staff and logs: PayPal's error name, issue and debug ID.
 */
class PayPalError extends RuntimeException
{
    public function __construct(string $message, public readonly ?string $issue = null, public readonly int $status = 0)
    {
        parent::__construct($message);
    }

    public static function fromResponse(string $what, Response $response): self
    {
        $name = $response->json('name');
        $issue = $response->json('details.0.issue');
        $debugId = $response->json('debug_id');
        $error = $response->json('error');

        $parts = array_filter([
            is_string($name) ? $name : (is_string($error) ? $error : null),
            is_string($issue) ? $issue : null,
            is_string($debugId) ? 'debug ID '.$debugId : null,
        ]);

        return new self(
            sprintf('PayPal refused the %s (HTTP %d%s).', $what, $response->status(), $parts === [] ? '' : ': '.implode(', ', $parts)),
            is_string($issue) ? $issue : null,
            $response->status(),
        );
    }
}
