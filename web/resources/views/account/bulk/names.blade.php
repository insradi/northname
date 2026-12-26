{{-- The chosen domains, by name. --}}
<ul class="names">
    @foreach ($items as $item)
        <li class="dom-name">{{ $format::domain($item->domain_name) }}</li>
    @endforeach
</ul>
