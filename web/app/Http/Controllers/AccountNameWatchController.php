<?php

namespace App\Http\Controllers;

use App\ClientArea\ClientAreaProblem;
use App\ClientArea\CurrentAccount;
use App\Http\Controllers\Concerns\UsesCurrentAccount;
use App\Models\NameWatch;
use App\NameWatch\NameWatches;
use App\Support\Localization\LocaleFormat;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * The names the account has us watch (P65): the list, adding one, going on with one for another year and stopping. Anybody
 * in the account may do all of it. The rules live in App\NameWatch\NameWatches.
 */
class AccountNameWatchController
{
    use UsesCurrentAccount;

    public function index(Request $request, NameWatches $watches): View
    {
        $this->openAccountOf($request);
        $account = $this->currentAccount($request);
        // A guest who chose a name in the search comes back here from the sign-in page with it.
        $typed = $request->query('name');

        return view('account.watched-names', [
            'account' => $account,
            'typed' => is_string($typed) ? Str::limit(trim($typed), 253, '') : '',
            'count' => count($watches->names($account)),
            'limit' => $watches->limit(),
        ]);
    }

    public function store(Request $request, NameWatches $watches): RedirectResponse
    {
        $data = $request->validateWithBag('watch', ['name' => ['required', 'string', 'max:320']], [], ['name' => __('Name')]);

        try {
            $watch = $watches->add($this->currentAccount($request), $this->customer($request), (string) $data['name']);
        } catch (ClientAreaProblem $problem) {
            throw ValidationException::withMessages(['name' => $problem->getMessage()])->errorBag('watch');
        }

        return $this->back(__('We are watching :domain for you.', ['domain' => LocaleFormat::domain($watch->domain)]));
    }

    public function keep(Request $request, NameWatch $watch, NameWatches $watches): RedirectResponse
    {
        $this->ofAccount($request, $watch);
        abort_unless($watch->ended_at === null, 404);
        $watches->keep($watch);

        return $this->back(__('We go on watching :domain for another year.', ['domain' => LocaleFormat::domain($watch->domain)]));
    }

    public function destroy(Request $request, NameWatch $watch, NameWatches $watches): RedirectResponse
    {
        $this->ofAccount($request, $watch);
        $watches->stop($watch);

        return $this->back(__('We no longer watch :domain.', ['domain' => LocaleFormat::domain($watch->domain)]));
    }

    /**
     * A name another account watches is not found at all.
     */
    private function ofAccount(Request $request, NameWatch $watch): void
    {
        abort_unless($watch->getAttribute('account_id') === $this->currentAccount($request)->id, 404);
    }

    /**
     * The link in an email names one of the watches: the page opens in its account, for somebody who works in several.
     */
    private function openAccountOf(Request $request): void
    {
        $id = $request->query('watch');
        $watch = is_numeric($id) ? NameWatch::query()->find((int) $id) : null;
        $user = $this->customer($request);
        $account = $watch === null ? null : $user->accounts()->whereKey($watch->getAttribute('account_id'))->first();

        if ($account !== null) {
            app(CurrentAccount::class)->open($user, $account);
        }
    }

    private function back(string $status): RedirectResponse
    {
        return redirect()->route('account.watched-names')->with('status', $status);
    }
}
