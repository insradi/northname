{{-- On every page of a demo (P76, App\Demo\Demo), so that nobody takes it for a shop. --}}
@if (\App\Demo\Demo::on())
    <aside class="demo-mark" aria-label="{{ __('Demo') }}">
        <div class="wrap">
            <p>
                <strong>{{ __('This is a demo.') }}</strong>
                {{ __('No domain is registered, no money moves and no email goes out.') }}
                <a href="{{ route('demo', ['locale' => app()->getLocale()]) }}">{{ __('What you can try') }}</a>
                <a href="{{ route('demo.emails', ['locale' => app()->getLocale()]) }}">{{ __('The emails') }}</a>
            </p>
        </div>
    </aside>
@endif
