<?php

namespace App\Enums;

/**
 * Where the delivery of a webhook event stands (P74).
 */
enum WebhookDeliveryStatus: string
{
    /** Not sent yet, or to be tried again at `next_attempt_at`. */
    case Pending = 'pending';
    case Delivered = 'delivered';
    /** Tried for a day without success. */
    case Failed = 'failed';
    /** The webhook was switched off before it got through. */
    case Dropped = 'dropped';
}
