@extends('layouts.account')

@php
    $format = \App\Support\Localization\LocaleFormat::class;
    $texts = \App\Dns\HistoryTexts::class;
    $text = \App\Dns\Records\RecordText::class;
    $target = \App\Forwarding\ForwardTarget::class;
    $name = $format::domain($domain->name);
    $undoError = $errors->getBag('dnsHistory')->first('undo');
@endphp

@section('page-title', __('DNS history of :domain', ['domain' => $name]))
@section('section', 'domains')

@section('page')
    <p class="intro"><a href="{{ route('account.domains.dns', $domain) }}">{{ __('Back to the DNS of :domain', ['domain' => $name]) }}</a></p>
    <p class="intro">{{ trans_choice('Every change to the zone in the last month: who made it, when, and what it changed. Undoing a change is a change of its own.|Every change to the zone in the last :count months: who made it, when, and what it changed. Undoing a change is a change of its own.', config()->integer('northname.dns.history_months'), ['count' => config()->integer('northname.dns.history_months')]) }}</p>

    @if ($undoError)
        <p class="error" role="alert">{{ $undoError }}</p>
    @endif

    <section class="panel" aria-labelledby="history-heading">
        <h2 id="history-heading" class="visually-hidden">{{ __('Changes') }}</h2>
        @if ($changes->isEmpty())
            <p class="muted">{{ __('No changes yet.') }}</p>
        @else
            <ul class="history">
                @foreach ($changes as $change)
                    <li>
                        <p><b>{{ $texts::kind($change) }}</b> <span class="muted">· {{ $format::dateTime($change->created_at) }} · {{ $texts::who($change) }}</span></p>
                        <ul class="diff">
                            @foreach ($change->beforeRecords() as $record)
                                <li class="removed"><span aria-hidden="true">− </span><span class="visually-hidden">{{ __('Removed') }}: </span>{{ $record->name }} {{ $record->type->value }} {{ $text::value($record->type, $record->content) }} <span class="muted">({{ $text::ttl($record->ttl) }})</span></li>
                            @endforeach
                            @foreach ($change->beforeForwards() as $forward)
                                <li class="removed"><span aria-hidden="true">− </span><span class="visually-hidden">{{ __('Removed') }}: </span>{{ $forward->name }} → {{ $target::readable($forward->target) }} <span class="muted">({{ $forward->permanent ? 301 : 302 }})</span></li>
                            @endforeach
                            @foreach ($change->afterRecords() as $record)
                                <li class="added"><span aria-hidden="true">+ </span><span class="visually-hidden">{{ __('Added') }}: </span>{{ $record->name }} {{ $record->type->value }} {{ $text::value($record->type, $record->content) }} <span class="muted">({{ $text::ttl($record->ttl) }})</span></li>
                            @endforeach
                            @foreach ($change->afterForwards() as $forward)
                                <li class="added"><span aria-hidden="true">+ </span><span class="visually-hidden">{{ __('Added') }}: </span>{{ $forward->name }} → {{ $target::readable($forward->target) }} <span class="muted">({{ $forward->permanent ? 301 : 302 }})</span></li>
                            @endforeach
                        </ul>
                        @if ($change->undoes)
                            <p class="fine">{{ __('Undoes the change of :time.', ['time' => $format::dateTime($change->undoes->created_at)]) }}</p>
                        @endif
                        @if ($change->undoneBy)
                            <p class="fine"><x-badge :status="[__('Undone'), 'muted']" /> {{ __(':time by :who', ['time' => $format::dateTime($change->undoneBy->created_at), 'who' => $texts::who($change->undoneBy)]) }}</p>
                        @elseif ($canUndo && $change->changedAnything())
                            <form method="POST" action="{{ route('account.domains.dns.history.undo', [$domain, $change]) }}" class="actions">
                                @csrf
                                <button type="submit" class="btn ghost small">{{ __('Undo this change') }}<span class="visually-hidden">: {{ $texts::kind($change) }}, {{ $format::dateTime($change->created_at) }}</span></button>
                            </form>
                        @endif
                    </li>
                @endforeach
            </ul>
        @endif
    </section>

    @include('account.partials.pager', ['paginator' => $changes])
@endsection
