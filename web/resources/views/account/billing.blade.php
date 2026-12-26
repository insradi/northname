@extends('layouts.account')

@section('page-title', __('Billing details'))
@section('section', 'account')

@section('subnav')
    @include('account.partials.settings-nav', ['active' => 'billing'])
@endsection

@section('page')
    <section class="panel">
        @if (! $canEdit)
            <p class="muted">{{ __('Only the account’s owners and billing members can do this.') }}</p>
            <dl class="whois">
                <dt>{{ __('VAT ID') }}</dt>
                <dd>{{ $account->vat_id ?? '–' }}</dd>
            </dl>
        @else
            <form method="POST" action="{{ route('account.billing.update') }}" class="stack">
                @csrf
                @method('PUT')

                <x-field name="vat_id" :label="__('VAT ID')" :value="old('vat_id', $account->vat_id)" autocomplete="off"
                    :hint="__('For businesses in the EU, with the country code first, e.g. FI12345678. It is printed on your invoices.')" />

                @if ($eInvoicing)
                    <h2>{{ __('E-invoices') }}</h2>
                    <p class="fine">{{ __('If your company receives invoices electronically, give the address here and your invoices are sent that way.') }}</p>
                    <x-field name="einvoice_address" :label="__('E-invoice address')" :value="old('einvoice_address', $account->einvoice_address)" autocomplete="off" />
                    <x-field name="einvoice_operator" :label="__('Operator')" :value="old('einvoice_operator', $account->einvoice_operator)" autocomplete="off" />
                @endif

                <p><button type="submit" class="btn">{{ __('Save') }}</button></p>
            </form>
        @endif
    </section>
@endsection
