@extends('layouts.account')

{{-- Support (P58): the account's requests, newest activity first. --}}
@section('page-title', __('Support'))
@section('section', 'support')

@section('page')
    <p class="intro">{{ __('Ask us about your domains, orders and account. We usually answer within :period.', ['period' => \App\Privacy\Period::minutes(config('northname.support.response_hours') * 60)]) }}</p>
    <p><a class="btn" href="{{ route('account.support.create') }}">{{ __('New support request') }}</a></p>

    @if ($tickets->isEmpty())
        <div class="panel">
            <p>{{ __('No support requests yet.') }}</p>
        </div>
    @else
        <div class="table-wrap">
            <table class="support-requests rows" role="table">
                <caption class="visually-hidden">{{ __('Support requests') }}</caption>
                <thead role="rowgroup">
                    <tr role="row">
                        <th scope="col" role="columnheader">{{ __('Request') }}</th>
                        <th scope="col" role="columnheader">{{ __('Status') }}</th>
                        <th scope="col" role="columnheader">{{ __('Last message') }}</th>
                    </tr>
                </thead>
                <tbody role="rowgroup">
                    @foreach ($tickets as $ticket)
                        <tr role="row">
                            <td role="cell">
                                <a href="{{ route('account.support.show', $ticket->uuid) }}">{{ $ticket->subject }}</a>
                                <br><small class="muted">{{ $ticket->reference() }}</small>
                            </td>
                            <td role="cell"><x-badge :status="\App\ClientArea\Labels::supportStatus($ticket)" /></td>
                            <td role="cell">{{ $ticket->last_message_at ? \App\Support\Localization\LocaleFormat::dateTime($ticket->last_message_at) : '–' }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>

        @include('account.partials.pager', ['paginator' => $tickets])
    @endif
@endsection
