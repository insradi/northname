@extends('layouts.account')

@section('page-title', __('Domains'))
@section('section', 'domains')

@section('page')
    @php
        $tabs = [
            'current' => __('Current'),
            'expiring' => __('Expiring soon'),
            'pending' => __('On their way'),
            'expired' => __('Expired'),
            'gone' => __('Moved away or deleted'),
            'all' => __('All'),
        ];
    @endphp

    <p class="intro">{{ trans_choice(':count domain in this account|:count domains in this account', $total, ['count' => $total]) }}</p>
    <p class="intro">
        @if ($canOrder)
            <a href="{{ route('account.transfer-in') }}">{{ __('Move domains here') }}</a> ·
        @endif
        <a href="{{ route('account.moves') }}">{{ __('Moves between accounts') }}</a> ·
        <a href="{{ route('account.watched-names') }}">{{ __('Names you watch') }}</a>
    </p>

    @if ($offers > 0)
        <p class="info"><a href="{{ route('account.moves') }}">{{ trans_choice('Somebody offers you domains. See the offer.|:count offers of domains wait for your answer.', $offers, ['count' => $offers]) }}</a></p>
    @endif

    <nav class="tabs" aria-label="{{ __('Show') }}">
        @foreach ($tabs as $key => $label)
            <a href="{{ route('account.domains', array_filter(['status' => $key === 'current' ? null : $key, 'q' => $search !== '' ? $search : null])) }}"
               @if ($key === $filter) aria-current="page" @endif>{{ $label }}</a>
        @endforeach
    </nav>

    <form method="GET" action="{{ route('account.domains') }}" class="filters" role="search">
        @if ($filter !== 'current')
            <input type="hidden" name="status" value="{{ $filter }}">
        @endif
        <div class="field">
            <label for="q">{{ __('Find a domain') }}</label>
            <input id="q" name="q" type="search" value="{{ $search }}" autocomplete="off">
        </div>
        <button type="submit" class="btn ghost">{{ __('Search') }}</button>
    </form>

    @if ($domains->isEmpty())
        <div class="panel">
            <p>{{ $total === 0 ? __('There are no domains in this account yet.') : __('No domains match.') }}</p>
            @if ($total === 0)
                <p><a class="btn" href="{{ route('home') }}#search">{{ __('Find a domain') }}</a></p>
            @endif
        </div>
    @else
        @php
            $chosen = is_array(old('domains')) ? old('domains') : [];
            $wrong = $errors->getBag('bulk')->first();
        @endphp
        {{-- One thing for many domains (P66): tick them, say what, and the next page asks the rest. --}}
        <form method="POST" action="{{ route('account.bulk.store') }}" data-choose>
            @csrf
            <input type="hidden" name="status" value="{{ $filter }}">
            <input type="hidden" name="q" value="{{ $search }}">
        <div class="table-wrap">
            <table class="rows" role="table">
                <caption class="visually-hidden">{{ __('Domains') }}</caption>
                <thead role="rowgroup">
                    <tr role="row">
                        @if ($actions !== [])
                            <th scope="col" role="columnheader" class="tick" data-label="{{ __('Choose all on this page') }}">
                                <input type="checkbox" data-choose-all hidden aria-label="{{ __('Choose all on this page') }}">
                                <span class="visually-hidden">{{ __('Choose') }}</span>
                            </th>
                        @endif
                        <th scope="col" role="columnheader">{{ __('Domain') }}</th>
                        <th scope="col" role="columnheader">{{ __('Status') }}</th>
                        <th scope="col" role="columnheader">{{ __('Health') }}</th>
                        <th scope="col" role="columnheader">{{ __('Expires') }}</th>
                        <th scope="col" role="columnheader">{{ __('Automatic renewal') }}</th>
                    </tr>
                </thead>
                <tbody role="rowgroup">
                    @foreach ($domains as $domain)
                        <tr role="row">
                            @if ($actions !== [])
                                <td role="cell" class="tick"><input type="checkbox" name="domains[]" value="{{ $domain->name }}" aria-label="{{ __('Choose :domain', ['domain' => \App\Support\Localization\LocaleFormat::domain($domain->name)]) }}" @checked(in_array($domain->name, $chosen, true))></td>
                            @endif
                            <td role="cell"><a class="dom-name" href="{{ route('account.domains.show', $domain) }}">@domain($domain->name)</a></td>
                            <td role="cell"><x-badge :status="\App\ClientArea\Labels::domainStatus($domain)" /></td>
                            <td role="cell"><x-badge :status="\App\Health\HealthTexts::badge($domain->healthCheck?->status)" /></td>
                            <td role="cell" data-label="{{ __('Expires') }}">{{ $domain->expires_at ? \App\Support\Localization\LocaleFormat::date($domain->expires_at) : '–' }}</td>
                            <td role="cell" data-label="{{ __('Automatic renewal') }}">{{ $domain->auto_renew ? __('On') : __('Off') }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>

        @if ($actions !== [])
            <div class="bulk">
                @if ($domains->hasPages() && $domains->total() <= $most)
                    <label class="choice" for="bulk-everything">
                        <input type="checkbox" id="bulk-everything" name="everything" value="1" @checked(old('everything'))>
                        <span>{{ __('All :count domains of this list, on every page', ['count' => $domains->total()]) }}</span>
                    </label>
                @endif
                <div class="filters">
                    <div class="field">
                        <label for="bulk-action">{{ __('With the ticked domains') }}</label>
                        <select id="bulk-action" name="action" required @if ($wrong) aria-invalid="true" aria-describedby="bulk-error" @endif>
                            <option value="">{{ __('Choose …') }}</option>
                            @foreach ($actions as $action)
                                <option value="{{ $action->value }}" @selected(old('action') === $action->value)>{{ \App\Portfolio\BulkTexts::choice($action) }}</option>
                            @endforeach
                        </select>
                    </div>
                    <button type="submit" class="btn ghost">{{ __('Go on') }}</button>
                </div>
                @if ($wrong)
                    <p class="error" id="bulk-error" role="alert">{{ $wrong }}</p>
                @endif
                <p class="fine">{{ __('Nothing happens yet: the next page shows what it means.') }}</p>
            </div>
        @endif
        </form>

        @include('account.partials.pager', ['paginator' => $domains])
    @endif
@endsection
