@extends('layouts.storefront')

{{-- The mailbox of a demo (P76, App\Demo\DemoMailbox). --}}
@section('noindex', 'yes')
@section('title', __('The emails').' · '.config('app.name'))

@section('content')
    <section class="page">
        <div class="wrap rules legal">
            <h1>{{ __('The emails') }}</h1>
            <p>{{ __('What the shop would have sent. The newest is first; each is kept for :days days.', ['days' => config()->integer('northname.demo.mail_days')]) }}</p>

            @if ($emails->isEmpty())
                <p class="muted">{{ __('There are none yet. Make an account or order something.') }}</p>
            @else
                <table class="rows" role="table">
                    <thead role="rowgroup">
                        <tr role="row">
                            <th role="columnheader" scope="col">{{ __('Subject') }}</th>
                            <th role="columnheader" scope="col">{{ __('To') }}</th>
                            <th role="columnheader" scope="col">{{ __('Sent') }}</th>
                        </tr>
                    </thead>
                    <tbody role="rowgroup">
                        @foreach ($emails as $email)
                            <tr role="row">
                                <td role="cell"><a href="{{ route('demo.email', ['locale' => app()->getLocale(), 'demoEmail' => $email->id]) }}">{{ $email->subject }}</a></td>
                                <td role="cell">{{ $email->recipient }}</td>
                                <td role="cell">@dateTime($email->created_at)</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
                @if ($emails->hasPages())
                    <nav class="pager" aria-label="{{ __('Pages') }}">
                        <span>@if ($emails->previousPageUrl()) <a href="{{ $emails->previousPageUrl() }}">{{ __('Newer') }}</a> @endif</span>
                        <span>@if ($emails->nextPageUrl()) <a href="{{ $emails->nextPageUrl() }}">{{ __('Older') }}</a> @endif</span>
                    </nav>
                @endif
            @endif
        </div>
    </section>
@endsection
