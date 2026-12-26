@extends('layouts.account')

{{-- Names somebody else has, which the account has us watch (P65). --}}
@section('page-title', __('Watched names'))
@section('section', 'domains')

@section('page')
    <p class="intro"><a href="{{ route('account.domains') }}">{{ __('Back to your domains') }}</a></p>
    <p class="intro">{{ __('Names that somebody else has. We look them up every night, and write to you when one expires, is being deleted or can be registered.') }}</p>

    <section class="panel" aria-labelledby="watch-heading">
        <h2 id="watch-heading">{{ __('Watch a name') }}</h2>
        <form method="POST" action="{{ route('account.watched-names.store') }}" class="stack">
            @csrf
            <x-field name="name" id="watch-name" :label="__('Name')" bag="watch" :value="old('name', $typed)" required maxlength="320" autocomplete="off" autocapitalize="off" spellcheck="false"
                :hint="__('With its ending, such as example.com.')" />
            <p class="actions"><button type="submit" class="btn">{{ __('Watch this name') }}</button></p>
        </form>
        <p class="fine">{{ __('It isn’t a reservation: once a name is free, whoever registers it first gets it. Its holder doesn’t hear that you are watching.') }}</p>
        <p class="fine">{{ __('You watch :count of the :limit names an account can. A watch ends after a year, and we ask you before it does.', ['count' => $count, 'limit' => $limit]) }}</p>
    </section>

    <livewire:client-area.watched-names :account="$account" />
@endsection
