@extends('layouts.storefront')

{{-- One email of a demo (P76). It stands in a frame of its own, where no script runs. --}}
@section('noindex', 'yes')
@section('title', $email->subject.' · '.config('app.name'))

@section('content')
    <section class="page">
        <div class="wrap rules legal">
            <h1>{{ $email->subject }}</h1>
            <p class="fine">{{ __('To :address, :date', ['address' => $email->recipient, 'date' => \App\Support\Localization\LocaleFormat::dateTime($email->created_at)]) }}</p>
            @if ($email->attachments)
                <p class="fine">{{ __('Attached: :files', ['files' => implode(', ', $email->attachments)]) }}</p>
            @endif
        </div>
        <div class="wrap">
            <iframe class="demo-email" title="{{ __('The email') }}" sandbox="allow-top-navigation-by-user-activation" srcdoc="{{ $email->page() }}"></iframe>
            <p><a href="{{ route('demo.emails', ['locale' => app()->getLocale()]) }}">{{ __('All emails') }}</a></p>
        </div>
    </section>
@endsection
