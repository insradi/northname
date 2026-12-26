<?php

namespace App\Http\Controllers;

use App\ClientArea\CurrentAccount;
use App\Enums\SupportChannel;
use App\Enums\SupportMessageKind;
use App\Enums\SupportTicketStatus;
use App\Helpdesk\SupportDesk;
use App\Http\Controllers\Concerns\UsesCurrentAccount;
use App\Models\Account;
use App\Models\SupportTicket;
use App\Support\Localization\LocaleFormat;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * Support in the client area (P58): the account's requests, a new one (about one of its domains or orders if the
 * customer picks one), and a request's conversation, where members write again or close it. Everyone in the account
 * sees its requests, like everything else in it; nobody else does.
 */
class AccountSupportController
{
    use UsesCurrentAccount;

    public function index(Request $request): View
    {
        $account = $this->currentAccount($request);

        return view('account.support', [
            'tickets' => SupportTicket::query()
                ->where('account_id', $account->id)
                ->orderByDesc('last_message_at')
                ->orderByDesc('id')
                ->paginate(config()->integer('northname.client_area.per_page')),
        ]);
    }

    public function create(Request $request): View
    {
        $account = $this->currentAccount($request);
        $domain = $request->filled('domain')
            ? $account->domains()->where('name', LocaleFormat::domainToAscii((string) $request->query('domain')) ?? '')->first()
            : null;
        $order = $request->filled('order') ? $account->orders()->where('uuid', (string) $request->query('order'))->first() : null;

        return view('account.support-new', [
            'domains' => $account->domains()->orderBy('name')->get(),
            'orders' => $account->orders()->latest('id')->limit(50)->get(),
            'domain' => $domain?->id,
            'order' => $order?->id,
        ]);
    }

    public function store(Request $request, SupportDesk $desk): RedirectResponse
    {
        $user = $this->customer($request);
        $account = $this->currentAccount($request);
        $data = $request->validate([
            'subject' => ['required', 'string', 'max:200'],
            'message' => ['required', 'string', 'max:'.config()->integer('northname.support.max_message_length')],
            'domain' => ['nullable', 'integer'],
            'order' => ['nullable', 'integer'],
        ]);

        $domain = isset($data['domain']) ? $account->domains()->whereKey((int) $data['domain'])->first() : null;
        $order = isset($data['order']) ? $account->orders()->whereKey((int) $data['order'])->first() : null;

        if (isset($data['domain']) && $domain === null) {
            throw ValidationException::withMessages(['domain' => __('Choose one of this account’s domains.')]);
        }

        if (isset($data['order']) && $order === null) {
            throw ValidationException::withMessages(['order' => __('Choose one of this account’s orders.')]);
        }

        $ticket = $desk->openForAccount($user, $account, (string) $data['subject'], (string) $data['message'], $domain, $order, $request->ip());

        return redirect()
            ->route('account.support.show', $ticket->uuid)
            ->with('status', __('Thank you. We received your request :reference and emailed you a confirmation.', ['reference' => $ticket->reference()]));
    }

    public function show(Request $request, SupportTicket $ticket): View
    {
        $this->ownTicket($request, $ticket);

        return view('account.support-request', [
            'ticket' => $ticket,
            'messages' => $ticket->messages()->where('kind', '!=', SupportMessageKind::Note->value)->with('author')->get(),
        ]);
    }

    public function reply(Request $request, SupportTicket $ticket, SupportDesk $desk): RedirectResponse
    {
        $this->ownTicket($request, $ticket);
        $data = $request->validateWithBag('reply', [
            'message' => ['required', 'string', 'max:'.config()->integer('northname.support.max_message_length')],
        ]);

        $desk->customerReply($ticket, (string) $data['message'], SupportChannel::Web, $this->customer($request));

        return redirect()->route('account.support.show', $ticket->uuid)->with('status', __('Your message has been sent.'));
    }

    public function close(Request $request, SupportTicket $ticket, SupportDesk $desk): RedirectResponse
    {
        $this->ownTicket($request, $ticket);

        if ($ticket->status !== SupportTicketStatus::Closed) {
            $desk->close($ticket, $this->customer($request));
        }

        return redirect()->route('account.support.show', $ticket->uuid)->with('status', __('The request is closed. Write in it again if you need us.'));
    }

    /**
     * A request of one of the customer's accounts: opening it switches to that account. Anything else is a 404, so
     * request IDs can't be probed.
     */
    private function ownTicket(Request $request, SupportTicket $ticket): Account
    {
        $user = $this->customer($request);
        $account = $ticket->account_id === null ? null : $user->accounts()->whereKey($ticket->account_id)->first();

        abort_unless($account !== null, 404);

        app(CurrentAccount::class)->open($user, $account);

        return $account;
    }
}
