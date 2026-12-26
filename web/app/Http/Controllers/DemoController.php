<?php

namespace App\Http\Controllers;

use App\Demo\DemoRegistry;
use App\Demo\DemoShop;
use App\Enums\PaymentGateway;
use App\Enums\PaymentRequestStatus;
use App\Http\Middleware\SecurityHeaders;
use App\Models\DemoEmail;
use App\Models\PaymentRequest;
use App\Models\User;
use App\Payments\PaymentSettlement;
use App\Payments\Settlement;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * The pages only a demo has (P76): what there is to try, its mailbox, and the test payment.
 */
class DemoController
{
    public function about(): View
    {
        return view('demo.about', [
            'taken' => array_slice(DemoRegistry::TAKEN, 5, 6),
            'code' => DemoRegistry::TRANSFER_CODE,
            'refused' => DemoRegistry::REFUSED,
            'customer' => DemoShop::CUSTOMER,
            'password' => DemoShop::PASSWORD,
        ]);
    }

    public function emails(): View
    {
        return view('demo.emails', ['emails' => DemoEmail::query()->latest('id')->simplePaginate(25)]);
    }

    public function email(string $locale, DemoEmail $demoEmail): View
    {
        // An email carries its styles in itself, and the frame it is shown in keeps to the policy of the page around it.
        SecurityHeaders::allow('style-src', SecurityHeaders::STYLES_IN_THE_PAGE);

        return view('demo.email', ['email' => $demoEmail]);
    }

    public function pay(Request $request, PaymentRequest $paymentRequest, PaymentSettlement $settlement): View|RedirectResponse
    {
        $this->guard($request, $paymentRequest);

        return $paymentRequest->status === PaymentRequestStatus::Open
            ? view('demo.pay', ['paymentRequest' => $paymentRequest, 'dueCents' => $settlement->remainingCents($paymentRequest)])
            : $this->toOrder($paymentRequest, __('This order is no longer waiting for payment.'));
    }

    public function paid(Request $request, PaymentRequest $paymentRequest, PaymentSettlement $settlement): RedirectResponse
    {
        $this->guard($request, $paymentRequest);
        $arrives = $request->validate(['arrives' => ['required', Rule::in(['all', 'half', 'nothing'])]])['arrives'];

        if ($paymentRequest->status !== PaymentRequestStatus::Open) {
            return $this->toOrder($paymentRequest, __('This order is no longer waiting for payment.'));
        }

        if ($arrives === 'nothing') {
            return $this->toOrder($paymentRequest, __('Nothing arrived. You can try again.'));
        }

        $due = $settlement->remainingCents($paymentRequest);
        $result = $settlement->receive($paymentRequest, $arrives === 'half' ? max(1, intdiv($due, 2)) : $due, 'demo-'.Str::ulid());

        return $this->toOrder($paymentRequest, $result->outcome === Settlement::PARTIAL
            ? __('Part of the payment arrived. Please pay the rest.')
            : __('Thank you, your payment arrived.'));
    }

    private function guard(Request $request, PaymentRequest $paymentRequest): void
    {
        $user = $request->user();

        abort_unless(
            $user instanceof User
            && $paymentRequest->order !== null
            && $paymentRequest->gateway === PaymentGateway::Demo
            && $user->accounts()->whereKey($paymentRequest->account_id)->exists(),
            404,
        );
    }

    private function toOrder(PaymentRequest $paymentRequest, string $status): RedirectResponse
    {
        return redirect()->route('account.orders.show', $paymentRequest->order?->uuid)->with('status', $status);
    }
}
