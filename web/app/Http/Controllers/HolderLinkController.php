<?php

namespace App\Http\Controllers;

use App\ClientArea\HolderDetails;
use App\ClientArea\HolderEmails;
use App\Models\Contact;
use App\Models\DataConfirmation;
use App\Support\Localization\Locales;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The links in the yearly "confirm your details" email and in the holder email check (P53). Signed and personal, so
 * they work without signing in. Opening one only shows; the button on the page confirms.
 */
class HolderLinkController
{
    public function details(Request $request, DataConfirmation $confirmation, HolderDetails $details): Response
    {
        if (! $request->hasValidSignature()) {
            return response()->view('security.link-expired', [], 403);
        }

        $account = $confirmation->account()->firstOrFail();
        Locales::apply($account->firstOwner()?->preferredLocale() ?? config()->string('app.locale'));

        // A holder's own link shows and confirms only that holder.
        $holder = $request->filled('holder')
            ? $account->contacts()->whereKey($request->integer('holder'))->firstOrFail()
            : null;
        $shown = $holder === null
            ? $confirmation->shown
            : array_values(array_filter($confirmation->shown, fn (array $row): bool => mb_strtolower($row['email']) === mb_strtolower($holder->email)));
        $done = false;

        if ($request->isMethod('post')) {
            $details->confirm($account, null, $confirmation, $holder);
            $done = true;
        }

        return response()->view('security.holder-details', [
            'holders' => $shown,
            'done' => $done,
            'forOwners' => $holder === null,
        ]);
    }

    public function email(Request $request, Contact $contact, HolderEmails $emails): Response
    {
        if (! $request->hasValidSignature() || ! hash_equals(sha1(mb_strtolower(trim($contact->email))), (string) $request->query('hash'))) {
            return response()->view('security.link-expired', [], 403);
        }

        Locales::apply($contact->account()->first()?->firstOwner()?->preferredLocale() ?? config()->string('app.locale'));

        if ($request->isMethod('post')) {
            $emails->verify($contact);
        }

        return response()->view('security.holder-email', [
            'email' => $contact->email,
            'done' => $contact->refresh()->email_verified_at !== null,
        ]);
    }
}
