{{-- What customers have to know now, on every page (P56, App\Notices\SiteNotices): one line each, and the rest on its own page. --}}
@php($siteNotices = \App\Notices\SiteNotices::current(request()->route('notice')))
@if ($siteNotices !== [])
    <aside class="site-notices" aria-label="{{ __('Notices') }}">
        <div class="wrap">
            <ul>
                @foreach ($siteNotices as $siteNotice)
                    <li><a href="{{ route('notices.show', $siteNotice['uuid']) }}">{{ $siteNotice['subject'] }}</a></li>
                @endforeach
            </ul>
        </div>
    </aside>
@endif
