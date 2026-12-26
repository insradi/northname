{{--
    What visitors of a domain without a website see (P61): that it is registered here, that it is for sale, or that it is
    suspended (P48). The service box has no app, so each is one finished file per language with nothing to load; nginx
    puts the name in (`nn_name`, `host`), so all parked domains share it. The client area shows the same page as a preview.

    $kind is one of App\Forwarding\WebHost::PAGES, $locale the language, $name the domain and $contact the address of its
    contact form, both ready to print.
--}}
@php
    $brand = \App\Support\Brand::class;
    $shop = rtrim((string) config('app.url'), '/');
    $logo = fn (string $file): string => 'data:image/svg+xml;base64,'.base64_encode((string) @file_get_contents(public_path("brand/{$file}.svg")));
@endphp
<!doctype html>
<html lang="{{ $locale }}">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title>{{ $name }}</title>
<style>
:root{--ground:#EDF1EF;--surface:#F9FBFA;--ink:#102029;--muted:#56676C;--line:#CAD4D2;--accent:#1F5E8C;--accent-ink:#FFFFFF;color-scheme:light}
@media (prefers-color-scheme:dark){:root{--ground:#0C151A;--surface:#121E24;--ink:#E2EBEA;--muted:#8FA1A4;--line:#23343B;--accent:#86BAE0;--accent-ink:#0C151A;color-scheme:dark}}
*{box-sizing:border-box}
body{margin:0;min-height:100vh;display:flex;flex-direction:column;background:var(--ground);color:var(--ink);font:17px/1.55 system-ui,-apple-system,"Segoe UI",sans-serif}
main{flex:1;display:grid;place-content:center;padding:48px 24px;text-align:center}
h1{margin:0 0 14px;font-size:clamp(30px,7vw,60px);line-height:1.08;letter-spacing:-.02em;overflow-wrap:anywhere}
p{margin:0 auto;max-width:46ch}
p + p{margin-top:12px}
.btn{display:inline-block;margin-top:14px;padding:13px 22px;border-radius:7px;background:var(--accent);color:var(--accent-ink);font-weight:600;text-decoration:none}
a{color:inherit}
:focus-visible{outline:2px solid var(--accent);outline-offset:3px}
footer{display:flex;flex-wrap:wrap;align-items:center;justify-content:center;gap:10px 26px;padding:18px 24px;border-top:1px solid var(--line);background:var(--surface);color:var(--muted);font-size:14px}
footer img{display:block;height:22px;width:auto}
</style>
</head>
<body>
<main>
<h1>{{ $name }}</h1>
@switch($kind)
@case(\App\Forwarding\WebHost::SALE)
<p>{{ __('This domain is for sale.', [], $locale) }}</p>
<p><a class="btn" href="{{ $contact }}">{{ __('Write to the owner', [], $locale) }}</a></p>
@break
@case(\App\Forwarding\WebHost::SUSPENDED)
<p>{{ __('This domain is suspended.', [], $locale) }}</p>
<p>{{ __('If it is yours, see the email we sent you about it.', [], $locale) }} <a href="{{ $shop.route('legal.contact', ['locale' => $locale], false) }}">{{ __('Contact us', [], $locale) }}</a></p>
@break
@default
<p>{{ __('This domain is registered at :brand. There is no website here yet.', [], $locale) }}</p>
@endswitch
</main>
<footer>
<a href="{{ $shop.route('home', ['locale' => $locale], false) }}"><picture><source srcset="{{ $logo('logo-horizontal-dark') }}" media="(prefers-color-scheme:dark)"><img src="{{ $logo('logo-horizontal') }}" alt="{{ $brand::name() }}" width="120" height="22"></picture></a>
@if ($kind !== \App\Forwarding\WebHost::SUSPENDED)
<a href="{{ $shop.route('account.domains', [], false) }}">{{ __('Is it yours? Set up its website', [], $locale) }}</a>
<a href="{{ $shop.route('abuse.create', ['locale' => $locale], false) }}">{{ __('Report abuse', [], $locale) }}</a>
@endif
</footer>
</body>
</html>
