{{--
    The names an account has us watch (P65). While a new one is being looked up, the list asks again every three seconds;
    the line under the heading is a polite live region, so screen readers hear when it is done.
--}}
@php
    $format = \App\Support\Localization\LocaleFormat::class;
    $texts = \App\NameWatch\WatchTexts::class;
    $soon = now()->addDays(60);
@endphp

<section class="panel" aria-labelledby="watched-heading" @if ($waiting) wire:poll.3s="look" @endif>
    <h2 id="watched-heading">{{ __('The names we watch for you') }}</h2>
    <p role="status" class="muted">{{ $waiting ? __('We are looking up the new one. This page shows by itself what we find.') : '' }}</p>

    @if ($watches->isEmpty())
        <p class="muted">{{ __('None yet.') }}</p>
    @else
        <ul class="findings">
            @foreach ($watches as $watch)
                <li wire:key="watch-{{ $watch->id }}">
                    <p>
                        <span class="dom-name">{{ $format::domain($watch->domain) }}</span>
                        <x-badge :status="$texts::status($watch)" />
                    </p>
                    <p>{{ $texts::about($watch) }}</p>
                    @if ($watch->ended_at === null)
                        <p class="fine">
                            @if ($watch->looked_at)
                                {{ __('Last looked up on :date.', ['date' => $format::date($watch->looked_at)]) }}
                            @endif
                            @if ($watch->ends_at)
                                {{ __('We watch it until :date.', ['date' => $format::date($watch->ends_at)]) }}
                            @endif
                            @if ($several && $watch->user)
                                {{ __('Emails go to :name.', ['name' => $watch->user->name]) }}
                            @endif
                        </p>
                    @endif
                    <div class="actions">
                        @if ($watch->stage === \App\Enums\WatchStage::Free)
                            <a class="btn small" href="{{ route('home', ['q' => $format::domain($watch->domain)]) }}#search">{{ __('Register it') }}<span class="visually-hidden"> {{ $format::domain($watch->domain) }}</span></a>
                        @endif
                        @if ($watch->ended_at !== null && $watch->end_reason !== \App\Enums\WatchEnd::Yours)
                            <form method="POST" action="{{ route('account.watched-names.store') }}">
                                @csrf
                                <input type="hidden" name="name" value="{{ $format::domain($watch->domain) }}">
                                <button type="submit" class="linkbtn">{{ __('Watch it again') }}<span class="visually-hidden"> {{ $format::domain($watch->domain) }}</span></button>
                            </form>
                        @elseif ($watch->ended_at === null && $watch->ends_at?->lt($soon))
                            <form method="POST" action="{{ route('account.watched-names.keep', $watch) }}">
                                @csrf
                                <button type="submit" class="btn ghost small">{{ __('Go on for another year') }}<span class="visually-hidden"> {{ $format::domain($watch->domain) }}</span></button>
                            </form>
                        @endif
                        <form method="POST" action="{{ route('account.watched-names.destroy', $watch) }}">
                            @csrf
                            @method('DELETE')
                            <button type="submit" class="linkbtn">{{ $watch->ended_at === null ? __('Stop watching') : __('Take off the list') }}<span class="visually-hidden"> {{ $format::domain($watch->domain) }}</span></button>
                        </form>
                    </div>
                </li>
            @endforeach
        </ul>
    @endif
</section>
