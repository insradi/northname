{{-- A status badge (P40): [label, tone] from App\ClientArea\Labels, tone ok / busy / bad / muted. --}}
@props(['status'])
<span {{ $attributes->merge(['class' => 'badge '.$status[1]]) }}>{{ $status[0] }}</span>
