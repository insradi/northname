<?php

namespace App\Http\Controllers;

use App\MailForwarding\Destinations;
use App\Models\MailDestination;
use App\Support\Localization\Locales;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The page behind the link that a mailbox gets before email is forwarded to it (P62). Only its reader has the link, so it
 * works without signing in, and as long as the mailbox is in use here. Opening it only shows; the buttons answer.
 */
class ForwardedMailController
{
    public function show(Request $request, MailDestination $destination, Destinations $destinations): Response
    {
        if (! $request->hasValidSignature()) {
            return response()->view('security.link-expired', [], 403);
        }

        Locales::apply((string) $destination->getAttribute('locale'));

        if ($request->isMethod('post')) {
            $destinations->answer($destination, $request->input('answer') === 'yes');
            $destination->refresh();
        }

        return response()->view('security.forwarded-mail', [
            'destination' => $destination,
            'addresses' => Destinations::addressesTo($destination),
            'answered' => $request->isMethod('post'),
        ]);
    }
}
