@extends('layouts.account')

@php
    $entryLabels = [
        'top_up' => __('Credit added'),
        'order_payment' => __('Order paid'),
        'refund' => __('Refund'),
        'withdrawal' => __('Paid out'),
        'adjustment' => __('Correction'),
        'bonus' => __('Bonus for an invitation'),
    ];
@endphp

@section('page-title', __('Account credit'))
@section('section', 'credit')

@section('page')
    <p class="intro">{{ __('Balance: :balance', ['balance' => \App\Support\Localization\LocaleFormat::money($balance)]) }}</p>
    <p class="fine">{{ __('Credit pays for orders and renewals at once. Refunds and overpayments are added here too.') }}</p>
    @if ($bonus > 0)
        <p class="fine">{{ __(':amount of it was a bonus for an invitation. It pays for orders like the rest, and is used first, but we don’t pay it out.', ['amount' => \App\Support\Localization\LocaleFormat::money($bonus)]) }}</p>
    @endif

    <section class="panel" aria-labelledby="add-heading">
        <h2 id="add-heading">{{ __('Add credit') }}</h2>
        @if (! $canTopUp)
            <p class="muted">{{ __('Only the account’s owners and billing members can do this.') }}</p>
        @elseif ($topUpMethods === [])
            <p class="muted">{{ __('Refunds and overpayments are added here. Adding credit yourself opens once a payment method is set up.') }}</p>
        @else
            <form method="POST" action="{{ route('account.credit.store') }}" class="form-grid">
                @csrf
                <x-field name="amount" :label="__('Add credit (€)')" inputmode="decimal" :value="old('amount')" required autocomplete="off" />
                <div class="field">
                    <label for="gateway">{{ __('Pay with') }}</label>
                    <select id="gateway" name="gateway" required @error('gateway') aria-invalid="true" aria-describedby="gateway-error" @enderror>
                        <option value="">{{ __('Choose one') }}</option>
                        @foreach ($topUpMethods as $value => $label)
                            <option value="{{ $value }}" @selected(old('gateway') === $value)>{{ $label }}</option>
                        @endforeach
                    </select>
                    @error('gateway')
                        <p class="error" id="gateway-error">{{ $message }}</p>
                    @enderror
                </div>
                <p class="field wide"><button type="submit" class="btn">{{ __('Add credit and pay') }}</button></p>
            </form>
        @endif
    </section>

    <section class="panel" aria-labelledby="history-heading">
        <h2 id="history-heading">{{ __('History') }}</h2>
        @if ($entries->isEmpty())
            <p class="muted">{{ __('Nothing here yet.') }}</p>
        @else
            <div class="table-wrap">
                <table class="rows" role="table">
                    <caption class="visually-hidden">{{ __('History') }}</caption>
                    <thead role="rowgroup">
                        <tr role="row">
                            <th scope="col" role="columnheader">{{ __('Date') }}</th>
                            <th scope="col" role="columnheader">{{ __('Description') }}</th>
                            <th scope="col" role="columnheader">{{ __('Amount') }}</th>
                            <th scope="col" role="columnheader">{{ __('Balance') }}</th>
                        </tr>
                    </thead>
                    <tbody role="rowgroup">
                        @foreach ($entries as $entry)
                            <tr role="row">
                                <td role="cell">@date($entry->created_at)</td>
                                <td role="cell">{{ $entryLabels[$entry->type->value] ?? $entry->type->value }}</td>
                                <td role="cell">@money($entry->amount_cents)</td>
                                <td role="cell" data-label="{{ __('Balance') }}">@money($entry->balance_after_cents)</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>

            @include('account.partials.pager', ['paginator' => $entries])
        @endif
    </section>
@endsection
