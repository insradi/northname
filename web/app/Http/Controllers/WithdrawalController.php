<?php

namespace App\Http\Controllers;

use App\Checkout\Withdrawals;
use App\Helpdesk\SupportProblem;
use App\Models\User;
use App\Support\Localization\LocaleFormat;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * The withdrawal function every online shop must have (P50; Consumer Protection Act 6:14 a §): `/{locale}/withdraw`,
 * linked from every page and from an order while it can be withdrawn from. The customer gives or confirms their name,
 * the order and where the confirmation goes, and sends the notice with one button. It needs no sign-in, and unlike the
 * support form it never drops a notice in silence: a filled-in robots' field is an error the person sees.
 */
class WithdrawalController
{
    /** Domains one notice can name. */
    private const MAX_DOMAINS = 50;

    public function create(Request $request): View
    {
        $customer = $this->customer($request);
        $number = strtoupper(trim($request->string('order')->toString()));

        return view('storefront.withdraw', [
            'customer' => $customer,
            'orders' => $customer === null ? [] : Withdrawals::offers($customer),
            'number' => preg_match('/^[0-9A-F]{8}$/', $number) === 1 ? $number : null,
        ]);
    }

    public function store(Request $request, Withdrawals $withdrawals): RedirectResponse
    {
        $customer = $this->customer($request);

        $data = $request->validate([
            'website' => ['prohibited'],
            // Repeated in the confirmation, so it can't be used to have us send somebody a link.
            'name' => [$customer === null ? 'required' : 'nullable', 'string', 'max:150', 'not_regex:#[/:@<>]|www\.#i'],
            'email' => [$customer === null ? 'required' : 'nullable', 'email', 'max:254'],
            'order_number' => ['nullable', 'required_without:domains', 'string', 'regex:/^\s*[0-9a-f]{8}\s*$/i'],
            'domains' => ['nullable', 'string', 'max:5000'],
        ], [
            'website.prohibited' => __('Your browser filled in a hidden field that must stay empty. Check the form and send it again.'),
            'name.not_regex' => __('Give your name without links or addresses.'),
            'order_number.required_without' => __('Give the order number, or the domains the order was for.'),
            'order_number.regex' => __('An order number has eight letters and digits. It is in the order confirmation we emailed you.'),
        ], [
            'name' => __('Your name'),
            'email' => __('Your email'),
            'order_number' => __('Order number'),
            'domains' => __('Domains'),
        ]);

        try {
            $ticket = $withdrawals->receive(
                $customer === null ? trim((string) $data['name']) : (string) $customer->name,
                $customer === null ? trim((string) $data['email']) : (string) $customer->email,
                isset($data['order_number']) ? (string) $data['order_number'] : null,
                $this->domains((string) ($data['domains'] ?? '')),
                app()->getLocale(),
                $request->ip(),
                $customer,
            );
        } catch (SupportProblem $problem) {
            throw ValidationException::withMessages(['email' => $problem->getMessage()]);
        }

        return redirect()->route('withdraw')->with('withdrawal_sent', $ticket->reference());
    }

    /**
     * @return list<string>
     */
    private function domains(string $typed): array
    {
        $domains = [];

        foreach (preg_split('/[\s,;]+/', trim($typed), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $name) {
            $domain = LocaleFormat::domainToAscii($name);

            if ($domain === null) {
                throw ValidationException::withMessages(['domains' => __(':name isn’t a domain name.', ['name' => mb_substr($name, 0, 60)])]);
            }

            $domains[$domain] = $domain;
        }

        if (count($domains) > self::MAX_DOMAINS) {
            throw ValidationException::withMessages(['domains' => __('Give at most :count domains, or only the order number.', ['count' => self::MAX_DOMAINS])]);
        }

        return array_values($domains);
    }

    private function customer(Request $request): ?User
    {
        $user = $request->user();

        return $user instanceof User && ! $user->is_staff ? $user : null;
    }
}
