<?php

namespace App\Http\Controllers;

use App\Enums\SupportChannel;
use App\Enums\SupportMessageKind;
use App\Helpdesk\SupportDesk;
use App\Helpdesk\SupportLinks;
use App\Helpdesk\SupportProblem;
use App\Http\Controllers\Concerns\NoticesRobots;
use App\Models\SupportTicket;
use App\Models\User;
use App\Support\Localization\LocaleFormat;
use App\Support\Localization\Locales;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;

/**
 * Support for anyone not signed in (P58): the public form, /{locale}/support, and a request's conversation through the
 * signed link in its emails. No captcha, as for the abuse form: a hidden field only robots fill, a form sent faster
 * than a person can type, a limit per address (routes/web.php) and a daily limit per email address. A robot is thanked
 * like everyone else, and nothing is stored.
 */
class SupportController
{
    use NoticesRobots;

    public function create(Request $request): View
    {
        $user = $request->user();

        return view('storefront.support', [
            'started' => encrypt(now()->getTimestamp()),
            'customer' => $user instanceof User && ! $user->is_staff,
        ]);
    }

    public function store(Request $request, SupportDesk $desk): RedirectResponse
    {
        if ($this->looksAutomated($request, config()->integer('northname.support.min_form_seconds'))) {
            return redirect()->route('support.create')->with('support_sent', '');
        }

        $data = $request->validate([
            'name' => ['required', 'string', 'max:150'],
            'email' => ['required', 'email', 'max:254'],
            'subject' => ['required', 'string', 'max:200'],
            'domain' => ['nullable', 'string', 'max:253'],
            'message' => ['required', 'string', 'max:'.config()->integer('northname.support.max_message_length')],
        ]);

        $typed = $data['domain'] ?? null;
        $typed = is_string($typed) ? trim($typed) : '';
        $domain = null;

        if ($typed !== '') {
            $domain = LocaleFormat::domainToAscii($typed);

            if ($domain === null) {
                throw ValidationException::withMessages(['domain' => __('That is not a domain name.')]);
            }
        }

        try {
            $ticket = $desk->openFromForm(
                (string) $data['name'],
                (string) $data['email'],
                (string) $data['subject'],
                (string) $data['message'],
                $domain,
                app()->getLocale(),
                $request->ip(),
            );
        } catch (SupportProblem $problem) {
            throw ValidationException::withMessages(['email' => $problem->getMessage()]);
        }

        return redirect()->route('support.create')->with('support_sent', $ticket->reference());
    }

    /**
     * A request's conversation for someone without an account. Opening the link shows it; the form on the page, which
     * posts to the same signed address, writes again.
     */
    public function request(Request $request, SupportTicket $ticket, SupportDesk $desk): Response|RedirectResponse
    {
        if (! $request->hasValidSignature() || ! $ticket->isGuest()) {
            return response()->view('support.link-expired', [], 403);
        }

        Locales::apply($ticket->locale);

        if ($request->isMethod('post')) {
            $data = $request->validate([
                'message' => ['required', 'string', 'max:'.config()->integer('northname.support.max_message_length')],
            ]);

            $desk->customerReply($ticket, (string) $data['message'], SupportChannel::Web, null, $ticket->email);

            return redirect()->to(SupportLinks::conversation($ticket))->with('status', __('Your message has been sent.'));
        }

        return response()->view('support.request', [
            'ticket' => $ticket,
            'messages' => $ticket->messages()->where('kind', '!=', SupportMessageKind::Note->value)->get(),
        ]);
    }
}
