{{--
    Alternate-language links for pages under /{locale}; pages without a language prefix get none. Whoever speaks none of the
    languages is sent to the page in the default one, and from the front page to the address that picks one (P70).
--}}
@php($route = request()->route())
@if ($route !== null && $route->getName() !== null && $route->hasParameter('locale'))
    @foreach (\App\Support\Localization\Locales::addresses($route->getName(), array_intersect_key($route->parameters(), array_flip($route->parameterNames()))) as $code => $address)
        <link rel="alternate" hreflang="{{ $code }}" href="{{ $address }}">
    @endforeach
@endif
