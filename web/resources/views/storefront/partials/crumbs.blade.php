{{-- Where a page is on the site (P70): $crumbs, name => address, and the page itself, $here. --}}
<nav class="crumbs" aria-label="{{ __('You are here') }}">
    <ol>
        @foreach ($crumbs as $name => $address)
            <li><a href="{{ $address }}">{{ $name }}</a></li>
        @endforeach
        <li aria-current="page">{{ $here }}</li>
    </ol>
</nav>
