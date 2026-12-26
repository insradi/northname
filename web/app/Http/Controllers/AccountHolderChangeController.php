<?php

namespace App\Http\Controllers;

use App\ClientArea\ClientAreaProblem;
use App\Enums\AccountRole;
use App\Enums\DelayedChangeKind;
use App\Enums\DelayedChangeStatus;
use App\Enums\HolderChangeStatus;
use App\Http\Controllers\Concerns\UsesCurrentAccount;
use App\Models\Domain;
use App\Models\HolderChange;
use App\Portfolio\HolderChanges;
use App\Portfolio\HolderTexts;
use App\Support\Localization\Locales;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;

/**
 * A new holder for a domain (P66): the page to ask for one (App\Livewire\ClientArea\NewHolder has the form), and the key the
 * registry may want, from an owner here or from the present holder through the link we emailed them.
 */
class AccountHolderChangeController
{
    use UsesCurrentAccount;

    public function show(Request $request, Domain $domain, HolderChanges $changes): View
    {
        $account = $this->own($request, $domain);
        $change = HolderChanges::open($domain);
        $last = HolderChange::query()->where('domain_id', $domain->id)->latest('id')->first();

        return view('account.domain-holder', [
            'domain' => $domain,
            'account' => $account,
            'present' => HolderChanges::present($domain),
            'change' => $change,
            'last' => $change === null && $last !== null && $last->status !== HolderChangeStatus::Done ? $last : null,
            'obstacle' => $changes->obstacle($domain),
            'rules' => HolderTexts::rules($domain->tld()->firstOrFail()->backend),
            'isOwner' => $this->customer($request)->roleIn($account) === AccountRole::Owner,
            'waitingChanges' => $domain->delayedChanges()->where('status', DelayedChangeStatus::Waiting->value)->where('kind', DelayedChangeKind::Holder->value)->get(),
        ]);
    }

    public function key(Request $request, Domain $domain, HolderChanges $changes): RedirectResponse
    {
        $this->own($request, $domain);
        $data = $request->validateWithBag('holder', ['key' => ['required', 'string', 'max:200']], [], ['key' => __('Key')]);

        return $this->then($domain, 'key', function (HolderChange $change) use ($changes, $data, $request): string {
            $changes->giveKey($change, (string) $data['key'], $this->customer($request));

            return match ($changes->awaitAnswer($change)->status) {
                HolderChangeStatus::Done => __('The registry has made the change.'),
                HolderChangeStatus::NeedsKey => throw new ClientAreaProblem(__('The registry didn’t accept that key.')),
                default => __('The key is on its way to the registry. This page shows what it says.'),
            };
        });
    }

    public function askAgain(Request $request, Domain $domain, HolderChanges $changes): RedirectResponse
    {
        $this->own($request, $domain);

        return $this->then($domain, 'change', function (HolderChange $change) use ($changes, $request): string {
            $changes->askForAnotherKey($change, $this->customer($request));

            return __('We have asked the registry for another key. The earlier one no longer works.');
        });
    }

    public function cancel(Request $request, Domain $domain, HolderChanges $changes): RedirectResponse
    {
        $this->own($request, $domain);

        return $this->then($domain, 'change', function (HolderChange $change) use ($changes, $request): string {
            $changes->cancel($change, $this->customer($request));

            return __('Cancelled. The holder stays the same.');
        });
    }

    /**
     * The present holder's own page: what they are asked to agree to, and where they enter the key. No sign-in, because the
     * signed link in their email is the proof; opening it changes nothing.
     */
    public function present(Request $request, HolderChange $holderChange, HolderChanges $changes): Response
    {
        if (! $request->hasValidSignature()) {
            return response()->view('security.link-expired', [], 403);
        }

        $move = $holderChange->move()->first();
        $owner = ($move?->fromAccount() ?? $holderChange->account())->first()?->firstOwner();
        Locales::apply($owner?->preferredLocale() ?? config()->string('app.locale'));

        $holder = (string) $request->query('holder');
        $waiting = HolderChanges::waitingFor($holderChange, $holder);
        $problem = null;
        $given = null;

        if ($request->isMethod('post')) {
            foreach ($waiting as $change) {
                if ($change->uuid !== $request->input('change')) {
                    continue;
                }

                try {
                    $changes->giveKey($change, $request->string('key')->toString(), null);
                    $given = $changes->awaitAnswer($change);
                } catch (ClientAreaProblem $refused) {
                    $problem = [$change->uuid => $refused->getMessage()];
                }
            }

            $waiting = HolderChanges::waitingFor($holderChange, $holder);
        }

        return response()->view('security.holder-key', [
            'waiting' => $waiting,
            // A key the registry refused is asked for again, with the reason; there is nothing to thank for.
            'given' => $given?->status === HolderChangeStatus::NeedsKey ? null : $given,
            'problem' => $problem ?? [],
        ], $problem === null ? 200 : 422);
    }

    /**
     * @param  callable(HolderChange): string  $do  Returns what to say when it is done
     */
    private function then(Domain $domain, string $field, callable $do): RedirectResponse
    {
        $change = HolderChanges::open($domain);

        try {
            if ($change === null) {
                throw new ClientAreaProblem(__('No change of holder is under way.'));
            }

            $status = $do($change);
        } catch (ClientAreaProblem $problem) {
            throw ValidationException::withMessages([$field => $problem->getMessage()])->errorBag('holder');
        }

        return redirect()->route('account.domains.holder', $domain)->with('status', $status);
    }
}
