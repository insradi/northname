<?php

namespace App\Api\Webhooks;

use App\Models\WebhookDelivery;
use RuntimeException;

/**
 * Why a delivery didn't arrive (P74). Only the code is kept, and said in the reader's language when they look.
 */
final class WebhookProblem extends RuntimeException
{
    public const NO_ADDRESS = 'no_address';

    public const NOT_PUBLIC = 'not_public';

    public const TIMEOUT = 'timeout';

    public const TLS = 'tls';

    public const NO_CONNECTION = 'no_connection';

    /** It answered, but not with a 2xx status. */
    public const REFUSED = 'refused';

    public function __construct(public readonly string $reason)
    {
        parent::__construct($reason);
    }

    public static function text(WebhookDelivery $delivery): string
    {
        return match ($delivery->problem) {
            self::NO_ADDRESS => __('The name of your server has no address in DNS.'),
            self::NOT_PUBLIC => __('Your server’s address isn’t on the public internet.'),
            self::TIMEOUT => __('Your server didn’t answer in time.'),
            self::TLS => __('Your server’s certificate isn’t valid for its name.'),
            self::NO_CONNECTION => __('Your server couldn’t be reached.'),
            self::REFUSED => __('Your server answered with status :status instead of 200.', ['status' => $delivery->response_status ?? '?']),
            default => '',
        };
    }
}
