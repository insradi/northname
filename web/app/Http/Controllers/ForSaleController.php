<?php

namespace App\Http\Controllers;

use App\ClientArea\ClientAreaProblem;
use App\Forwarding\OwnerMessages;
use App\Http\Controllers\Concerns\NoticesRobots;
use App\Models\Domain;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Writing to the owner of a domain whose page says it is for sale (P61): /{locale}/for-sale/{domain}, where the button
 * on that page leads. The owner's address is never shown, and a domain that isn't for sale isn't found here.
 */
class ForSaleController
{
    use NoticesRobots;

    public function show(Request $request): View
    {
        return view('storefront.for-sale', [
            'domain' => $this->domain($request),
            'started' => encrypt(now()->getTimestamp()),
        ]);
    }

    public function send(Request $request, OwnerMessages $messages): RedirectResponse
    {
        $domain = $this->domain($request);
        $thanks = redirect()->route('for-sale', ['domain' => $domain->name])->with('owner_message_sent', true);

        if ($this->looksAutomated($request, config()->integer('northname.forwarding.min_form_seconds'))) {
            return $thanks;
        }

        $data = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'email' => ['required', 'email', 'max:254'],
            'message' => ['required', 'string', 'max:'.config()->integer('northname.forwarding.max_message_length')],
        ]);

        try {
            $messages->send($domain, (string) $data['name'], (string) $data['email'], (string) $data['message']);
        } catch (ClientAreaProblem $problem) {
            throw ValidationException::withMessages(['message' => $problem->getMessage()]);
        }

        return $thanks;
    }

    private function domain(Request $request): Domain
    {
        $name = $request->route('domain');
        $domain = is_string($name) ? OwnerMessages::domainForSale($name) : null;

        abort_unless($domain instanceof Domain, 404);

        return $domain;
    }
}
