{{-- A service's records in the DNS of all of them: which service, what it needs, and what changes before anything does. --}}
@php
    $texts = \App\Dns\Templates\TemplateTexts::class;
@endphp

<section class="panel" aria-labelledby="chosen-heading">
    <h2 id="chosen-heading">{{ __('The domains') }}</h2>
    @include('account.bulk.names')
</section>

@if ($template === null)
    @foreach ($categories as $group)
        <section class="panel" aria-labelledby="category-{{ $group['category']->value }}">
            <h2 id="category-{{ $group['category']->value }}">{{ $group['label'] }}</h2>
            <ul class="templates">
                @foreach ($group['templates'] as $choice)
                    <li>
                        <a href="{{ route('account.bulk.show', ['bulkRun' => $run, 'service' => $choice->serviceId]) }}">
                            <b>{{ $choice->serviceName }}</b>
                            <small>{{ $texts::description($choice) }}</small>
                        </a>
                    </li>
                @endforeach
            </ul>
        </section>
    @endforeach
@else
    <section class="panel" aria-labelledby="values-heading">
        <h2 id="values-heading">{{ $template->serviceName }}</h2>
        <p>{{ $texts::description($template) }} <a href="{{ route('account.bulk.show', $run) }}">{{ __('Another service') }}</a></p>
        <p class="fine">{{ __('What you write here goes into every one of the domains. A value the service gives each domain separately is better set on that domain’s own page.') }}</p>
        <form method="POST" action="{{ route('account.bulk.preview', $run) }}" class="stack">
            @csrf
            <input type="hidden" name="service" value="{{ $template->serviceId }}">
            @include('account.partials.template-fields', ['name' => null])
            <p><button type="submit" class="btn">{{ __('Show the changes') }}</button></p>
        </form>
    </section>

    @if ($plans !== null)
        @php
            $ready = array_filter($plans, fn ($plan) => ! is_string($plan));
        @endphp
        <section class="panel" aria-labelledby="changes-heading">
            <h2 id="changes-heading">{{ __('What changes') }}</h2>
            @foreach ($plans as $name => $plan)
                <h3 class="dom-name">{{ $format::domain($name) }}</h3>
                @if (is_string($plan))
                    <p class="muted">{{ $plan }}</p>
                @else
                    @include('account.partials.dns-changes', ['plan' => $plan])
                @endif
            @endforeach

            @if ($ready !== [])
                <form method="POST" action="{{ route('account.bulk.start', $run) }}">
                    @csrf
                    <input type="hidden" name="service" value="{{ $template->serviceId }}">
                    <input type="hidden" name="host" value="{{ $input['host'] }}">
                    @foreach ($input['values'] as $variable => $value)
                        <input type="hidden" name="values[{{ $variable }}]" value="{{ $value }}">
                    @endforeach
                    @foreach ($ready as $name => $plan)
                        <input type="hidden" name="shown[{{ $name }}]" value="{{ $plan->fingerprint() }}">
                    @endforeach
                    <button type="submit" class="btn">{{ trans_choice('Change :count domain|Change :count domains', count($ready), ['count' => count($ready)]) }}</button>
                </form>
                <p class="fine">{{ __('You can undo it for each domain, on its DNS page.') }}</p>
            @endif
        </section>
    @endif
@endif
