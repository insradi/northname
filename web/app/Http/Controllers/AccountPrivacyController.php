<?php

namespace App\Http\Controllers;

use App\ClientArea\ClientAreaProblem;
use App\ClientArea\IdentityCheck;
use App\Http\Controllers\Concerns\UsesCurrentAccount;
use App\Privacy\AccountClosing;
use App\Privacy\DataExport;
use App\Support\Audit;
use App\Support\Brand;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

/**
 * Account → Your data (P57): downloading everything Northname holds about the customer, and closing their account.
 * Both ask for the password again, and the authenticator code when the customer uses one.
 */
class AccountPrivacyController
{
    use UsesCurrentAccount;

    public function show(Request $request, AccountClosing $closing): View
    {
        $user = $this->customer($request);

        return view('account.privacy', [
            'user' => $user,
            'blockers' => $closing->blockers($user),
            'bonusLost' => $closing->bonusLost($user),
            'days' => config()->integer('northname.retention.closed_account_days'),
        ]);
    }

    public function export(Request $request, IdentityCheck $identity, DataExport $export): JsonResponse
    {
        $user = $this->customer($request);
        $data = $this->confirmation($request, 'export');

        try {
            $identity->verify($user, $data['password'], $data['code']);
        } catch (ClientAreaProblem $problem) {
            throw ValidationException::withMessages(['password' => $problem->getMessage()])->errorBag('export');
        }

        Audit::record('account.data_exported', $user);

        return response()->json($export->for($user), 200, [
            'Content-Disposition' => 'attachment; filename="'.Brand::fileName('data-'.now()->format('Y-m-d').'.json').'"',
            'Cache-Control' => 'no-store, private',
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    public function close(Request $request, AccountClosing $closing): Response|RedirectResponse
    {
        $user = $this->customer($request);

        // The page lists what has to be done first; nothing to confirm until then.
        if ($closing->blockers($user) !== []) {
            return redirect()->route('account.privacy');
        }

        $data = $this->confirmation($request, 'close', ['confirm' => ['accepted']]);

        try {
            $closing->close($user, $data['password'], $data['code']);
        } catch (ClientAreaProblem $problem) {
            throw ValidationException::withMessages(['password' => $problem->getMessage()])->errorBag('close');
        }

        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return response()->view('account.closed', ['days' => config()->integer('northname.retention.closed_account_days')]);
    }

    /**
     * @param  array<string, list<string>>  $rules
     * @return array{password: string, code: ?string}
     */
    private function confirmation(Request $request, string $bag, array $rules = []): array
    {
        $data = $request->validateWithBag($bag, [
            'password' => ['required', 'string'],
            'code' => ['nullable', 'string', 'max:20'],
            ...$rules,
        ], [], [
            'password' => __('Password'),
            'code' => __('Authenticator code'),
            'confirm' => __('The confirmation'),
        ]);

        return [
            'password' => (string) $data['password'],
            'code' => isset($data['code']) ? (string) $data['code'] : null,
        ];
    }
}
