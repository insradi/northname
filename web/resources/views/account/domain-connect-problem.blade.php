@extends('layouts.account')

{{-- A Domain Connect link that can't be followed (P63). Nothing was changed. --}}

@section('page-title', __('Nothing was changed'))
@section('section', 'domains')

@section('page')
    <section class="panel" aria-labelledby="problem-heading">
        <h2 id="problem-heading" class="visually-hidden">{{ __('What happened') }}</h2>
        <p class="warning">{{ $message }}</p>
        <p class="actions">
            @if ($returnUrl)
                <a class="btn" href="{{ $returnUrl }}">{{ __('Back to the service') }}</a>
            @endif
            <a href="{{ route('account.domains') }}">{{ __('Your domains') }}</a>
        </p>
    </section>
@endsection
