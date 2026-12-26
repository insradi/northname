{{-- Every error page (P51): 403, 404, 419, 429, 500 and 503 of Laravel end up here. Its own has its styles in the page, which our
     policy for browsers doesn't let through, and says no more than "Not Found". It may ask nothing of the database: that can be what is
     broken. --}}
@php
    use App\Support\Localization\Locales;

    $locale = Locales::supportedOrNull(request()->segment(1)) ?? Locales::supportedOrNull(request()->cookie(Locales::COOKIE)) ?? app()->getLocale();
    [$heading, $more] = match ((int) trim($__env->yieldContent('code'))) {
        401, 403 => [__('This page isn’t for you.', [], $locale), __('Perhaps you are signed in as somebody else.', [], $locale)],
        404 => [__('There is no such page.', [], $locale), __('The address may have a mistake in it, or the page has moved.', [], $locale)],
        419 => [__('The page was open for too long.', [], $locale), __('Go back, load the page again, and send the form once more.', [], $locale)],
        429 => [__('That was too quick for us.', [], $locale), __('Wait a minute, then try again.', [], $locale)],
        503 => [__('We will be back in a moment.', [], $locale), __('Something is being put in order. Your domains, websites and email work as usual.', [], $locale)],
        default => [__('Something went wrong here.', [], $locale), __('It isn’t anything you did. Try again in a moment, and write to us if it goes on.', [], $locale)],
    };
@endphp
<!doctype html>
<html lang="{{ $locale }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>{{ $heading }} · {{ config('app.name') }}</title>
    <style nonce="{{ \Illuminate\Support\Facades\Vite::cspNonce() }}">
        :root { color-scheme: light dark; }
        body { margin: 0; min-height: 100vh; display: grid; place-items: center; font: 1.05rem/1.6 system-ui, sans-serif; background: Canvas; color: CanvasText; }
        main { max-width: 34rem; padding: 2rem; }
        h1 { font-size: 1.6rem; line-height: 1.3; margin: 0 0 .75rem; }
        p { margin: 0 0 1rem; }
        small { opacity: .75; }
    </style>
</head>
<body>
<main>
    <h1>{{ $heading }}</h1>
    <p>{{ $more }}</p>
    <p><a href="{{ url('/') }}">{{ config('app.name') }}</a></p>
    <p><small>@yield('code')</small></p>
</main>
</body>
</html>
