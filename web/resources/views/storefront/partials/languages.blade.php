{{-- The same page in the shop's other languages. --}}
<nav class="langs" aria-label="{{ __('Language') }}">
    @foreach (\App\Support\Localization\Locales::codes() as $code)
        <a href="{{ route('locale.switch', ['locale' => $code, 'redirect' => request()->getRequestUri()]) }}"
           hreflang="{{ $code }}" lang="{{ $code }}" title="{{ \App\Support\Localization\Locales::name($code) }}"
           @if ($code === app()->getLocale()) aria-current="true" @endif>{{ strtoupper($code) }}</a>
    @endforeach
</nav>
