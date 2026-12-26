<?php

namespace App\Helpdesk;

use App\Models\SupportTicket;
use Illuminate\Support\Facades\URL;

/**
 * Where a support request's emails send the customer (P58): its page in the client area, or, for someone who wrote
 * without an account, a signed link that works for `northname.support.guest_link_days` (each email carries a fresh
 * one).
 */
final class SupportLinks
{
    public static function conversation(SupportTicket $ticket): string
    {
        if (! $ticket->isGuest()) {
            return route('account.support.show', ['ticket' => $ticket->uuid]);
        }

        return URL::temporarySignedRoute(
            'support.request',
            now()->addDays(config()->integer('northname.support.guest_link_days')),
            ['ticket' => $ticket->uuid],
        );
    }
}
