{{--
    What fwd., park. and mx1. under the shop's domain show (P60): the service box's own names. The box has no app, so this
    is one finished file, in every language and with nothing to load.
--}}
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title>{{ \App\Support\Brand::name() }}</title>
<style>
:root { color-scheme: light dark; }
body { margin: 0; min-height: 100vh; display: grid; place-items: center; font: 1.05rem/1.6 system-ui, sans-serif; }
main { max-width: 34rem; padding: 2rem; }
h1 { font-size: 1.5rem; margin: 0 0 1rem; }
</style>
</head>
<body>
<main>
<h1><a href="{{ config('app.url') }}">{{ \App\Support\Brand::name() }}</a></h1>
@foreach (\App\Support\Localization\Locales::codes() as $locale)
<p lang="{{ $locale }}">{{ __('This address belongs to :brand. Domains and email are forwarded here; there is nothing to see.', [], $locale) }}</p>
@endforeach
</main>
</body>
</html>
