<?php

namespace App\Http\Controllers;

use App\Mail\Ses\SesFeedback;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * POST /mail/webhooks/ses (P44): SNS delivers Amazon SES's bounce, complaint and delivery notifications here, and asks
 * once to confirm the subscription. SesFeedback checks SNS's signature and the topic before anything happens.
 */
class SesWebhookController extends Controller
{
    public function __invoke(Request $request, SesFeedback $feedback): Response
    {
        return match ($feedback->receive($request->getContent())) {
            // Not set up yet: SNS tries again later, by when the topic may be in Settings → Email.
            SesFeedback::NOT_SET_UP => response('Not set up.', 503),
            SesFeedback::REFUSED => response('Refused.', 403),
            default => response('OK', 200),
        };
    }
}
